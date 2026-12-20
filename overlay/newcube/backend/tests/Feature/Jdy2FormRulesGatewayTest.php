<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay（第四波 Z2）：网关 /api/v1/forms/rules* —— 设计权限、跨企业、只转发白名单参数、改规则记 forms.rule_change 审计。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit tests/Feature/Jdy2FormRulesGatewayTest.php
 */
class Jdy2FormRulesGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|form-rules-test', 'Accept' => 'application/json'];

    private string $spool = '';

    /** @var list<ClientRequest> */
    private array $formsCalls = [];

    private string $maintain = 'edit';

    /** @var list<int> */
    private array $designable = [3];

    private string $identity = '管理员';

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->spool = sys_get_temp_dir().'/jdy2-z2-spool-'.bin2hex(random_bytes(4));
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_log.enabled' => true,
            'jdy2_log.spool_dir' => $this->spool,
        ]);
        $this->fake();
    }

    protected function tearDown(): void
    {
        // setUp 没走完时 spool 是空串，不能 glob('/*')：会删掉系统根目录下的 /bin 等链接
        foreach ($this->spool === '' ? [] : (glob($this->spool.'/*') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($this->spool);
        parent::tearDown();
    }

    private function fake(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->formsCalls = [];
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => $this->identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active', 'exempt' => true], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => $this->identity === '企业超级管理员' ? 'super_admin' : 'admin', 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/form-designer/maintain-access')) {
                return Http::response(['access' => $this->maintain], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/system-apps/designable')) {
                return Http::response(['items' => array_map(static fn ($id) => ['id' => $id], $this->designable)], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/menu')) {
                return Http::response([], 200);
            }
            if (str_contains($url, 'forms.stub')) {
                $this->formsCalls[] = $request;
                if ($request->method() === 'PATCH') {
                    return Http::response(['code' => 'OK', 'data' => [
                        'before' => ['id' => 'r1', 'type' => 'unique', 'name' => '旧', 'config' => ['fields' => ['a']], 'created_at' => 'x'],
                        'rule' => ['id' => 'r1', 'type' => 'unique', 'name' => '新', 'config' => ['fields' => ['a', 'b']], 'created_at' => 'x'],
                    ]], 200);
                }
                if ($request->method() === 'POST' && str_ends_with(parse_url($url, PHP_URL_PATH), '/forms/rules')) {
                    $body = $request->data();
                    if (($body['type'] ?? '') === 'bad') {
                        return Http::response(['code' => 'FORM_RULE_INVALID', 'message' => 'x'], 422);
                    }

                    return Http::response(['code' => 'OK', 'data' => ['before' => null, 'rule' => ['id' => 'r9', 'type' => 'unique', 'name' => 'n', 'config' => []]]], 201);
                }

                return Http::response(['code' => 'OK', 'data' => ['rules' => []]], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return list<array<string, mixed>> */
    private function audits(): array
    {
        $out = [];
        foreach (glob($this->spool.'/*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $j = json_decode($line, true);
                if (is_array($j) && ($j['action'] ?? '') === 'forms.rule_change') {
                    $out[] = $j;
                }
            }
        }

        return $out;
    }

    public function test_designer_can_list_and_identity_comes_from_login(): void
    {
        $r = $this->withHeaders(self::AUTH + ['X-Company-Id' => '99', 'X-User-Id' => '1'])
            ->getJson('/api/v1/forms/rules?system_id=3&column_id=17&evil=1');
        $r->assertOk();
        $this->assertCount(1, $this->formsCalls);
        $call = $this->formsCalls[0];
        $this->assertSame('12', $call->header('X-Company-Id')[0]);
        $this->assertSame('5', $call->header('X-User-Id')[0]);
        $this->assertStringContainsString('system_id=3', $call->url());
        $this->assertStringNotContainsString('evil', $call->url());
        $this->assertSame([], $this->audits(), '只读不记审计');
    }

    public function test_without_designer_permission_is_denied_and_audited_on_write(): void
    {
        $this->maintain = 'view';
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/rules?system_id=3&column_id=17')->assertStatus(403);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/rules', ['system_id' => 3, 'column_id' => 17, 'type' => 'unique'])->assertStatus(403);
        $this->assertSame([], $this->formsCalls);
        $a = $this->audits();
        $this->assertCount(1, $a);
        $this->assertSame('denied', $a[0]['result']);
    }

    public function test_system_not_designable_or_other_company_is_denied(): void
    {
        // 别的企业的应用 / 自己企业里没有搭建权限的应用：都不在 designable 列表里
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/rules?system_id=4&column_id=17')->assertStatus(403);
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/rules/r1', ['system_id' => 4, 'column_id' => 17, 'enabled' => false])->assertStatus(403);
        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/forms/rules/r1?system_id=4&column_id=17')->assertStatus(403);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/rules/dry-run', ['system_id' => 4, 'column_id' => 17, 'values' => []])->assertStatus(403);
        $this->assertSame([], $this->formsCalls);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/rules?column_id=17')->assertStatus(422);
    }

    public function test_write_forwards_whitelist_and_records_diff(): void
    {
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/rules', [
            'system_id' => 3, 'column_id' => 17, 'type' => 'unique', 'config' => ['fields' => ['a']], 'company_id' => 99, 'created_by' => 1,
        ])->assertStatus(201);
        $body = $this->formsCalls[0]->data();
        $this->assertSame(['system_id', 'column_id', 'type', 'config'], array_keys($body));

        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/rules/r1', ['system_id' => 3, 'column_id' => 17, 'name' => '新'])->assertOk();
        $a = $this->audits();
        $this->assertCount(2, $a);
        $this->assertSame('success', $a[1]['result']);
        $this->assertSame('forms', $a[1]['module']);
        $this->assertSame('r1', $a[1]['target_id']);
        $this->assertSame(12, $a[1]['company_id']);
        $this->assertSame('update', $a[1]['diff']['op']);
        $this->assertSame(['fields' => ['a']], $a[1]['diff']['before']['config']);
        $this->assertSame(['fields' => ['a', 'b']], $a[1]['diff']['after']['config']);
        $this->assertArrayNotHasKey('created_at', $a[1]['diff']['after']);

        // 配置不合法（forms 422）：不记成功也不记失败
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/rules', ['system_id' => 3, 'column_id' => 17, 'type' => 'bad'])->assertStatus(422);
        $this->assertCount(2, $this->audits());

        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/forms/rules/r1?system_id=3&column_id=17')->assertOk();
        $last = $this->formsCalls[count($this->formsCalls) - 1];
        $this->assertSame('DELETE', $last->method());
        $this->assertStringContainsString('/api/v1/forms/rules/r1?system_id=3&column_id=17', $last->url());
        $this->assertSame('delete', $this->audits()[2]['diff']['op']);

        // id 只认小写字母数字
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/rules/..%2Fx', ['system_id' => 3, 'column_id' => 17])->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/rules/..%2Fx', ['system_id' => 3, 'column_id' => 17])->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
    }

    public function test_dry_run_carries_super_admin_flag(): void
    {
        $this->identity = '企业超级管理员';
        $this->fake();
        $this->withHeaders(self::AUTH + ['X-Form-Is-Super-Admin' => '0'])
            ->postJson('/api/v1/forms/rules/dry-run', ['system_id' => 3, 'column_id' => 17, 'values' => ['a' => 1]])->assertOk();
        $call = $this->formsCalls[0];
        $this->assertStringEndsWith('/forms/rules/dry-run', parse_url($call->url(), PHP_URL_PATH));
        $this->assertSame(['system_id' => 3, 'column_id' => 17, 'values' => ['a' => 1]], $call->data());
        // 超管身份由网关按登录人算，不认请求里带的头
        $this->assertSame('1', $call->header('X-Form-Is-Super-Admin')[0]);

        $this->identity = '管理员';
        $this->fake();
        $this->withHeaders(self::AUTH + ['X-Form-Is-Super-Admin' => '1'])
            ->postJson('/api/v1/forms/rules/dry-run', ['system_id' => 3, 'column_id' => 17, 'values' => []])->assertOk();
        $this->assertSame('0', $this->formsCalls[0]->header('X-Form-Is-Super-Admin')[0]);
    }

    public function test_unauthenticated_is_rejected(): void
    {
        $this->getJson('/api/v1/forms/rules?system_id=3&column_id=17')->assertStatus(401);
        $this->assertSame([], $this->formsCalls);
    }
}
