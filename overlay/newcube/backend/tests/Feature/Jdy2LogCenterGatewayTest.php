<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectLogCenterMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Providers\Jdy2AdminMenuServiceProvider;
use App\Providers\LogCenterBridgeServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\LogCenterExport;
use App\Support\Jdy2\LogCenterGateway;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 平台后台 X2：日志中心网关桥（overlay 新增文件）—— /api/v1/platform/logs*、/api/v1/tenant/logs*、导出、菜单注入。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2LogCenterGatewayTest
 * Http::fake 假装 users / company / billing / log-service，不连任何真服务。
 */
class Jdy2LogCenterGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|log-test', 'Accept' => 'application/json'];

    private const GW_TOKEN = 'log-gw-test-token-0001';

    /** @var list<ClientRequest> */
    private array $logCalls = [];

    /** log-service 假响应：null = 连不上；callable = 按请求生成 */
    private mixed $logReply = null;

    /** billing 权益快照（null = billing 不通） */
    private ?array $entitlements = ['edition' => 'FREE', 'enforce' => true, 'exempt' => false, 'features' => []];

    private string $tmp = '';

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
        $this->tmp = sys_get_temp_dir().'/jdy2-x2-test-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/spool', 0700, true);
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.billing_internal_token' => 'billing-internal-x',
            'atomic.billing_enforce' => true,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_log.enabled' => true,
            'jdy2_log.spool_dir' => $this->tmp.'/spool',
            'jdy2_log_center.enabled' => true,
            'jdy2_log_center.url' => 'http://log.stub',
            'jdy2_log_center.gateway_token' => self::GW_TOKEN,
            'jdy2_log_center.tenant.enabled' => true,
            'jdy2_log_center.export.dir' => $this->tmp.'/export',
        ]);
        $this->logReply = fn (ClientRequest $r) => Http::response(['code' => 'OK', 'message' => '', 'data' => ['items' => [], 'page' => 1, 'per_page' => 20, 'total' => 0]], 200);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            exec('rm -rf '.escapeshellarg($this->tmp));
        }
        parent::tearDown();
    }

    private function fake(int $companyId = 1, string $identity = '企业超级管理员', bool $platform = true, int $userId = 5): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->logCalls = [];
        Http::fake(function (ClientRequest $request) use ($companyId, $identity, $platform, $userId) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => $userId, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'billing.stub') && str_contains($url, '/entitlements/')) {
                return $this->entitlements === null ? Http::response('boom', 500) : Http::response(['code' => 'OK', 'data' => $this->entitlements], 200);
            }
            if (str_contains($url, 'log.stub')) {
                $this->logCalls[] = $request;
                if ($this->logReply === null) {
                    return Http::failedConnection('cURL error 7: Failed to connect');
                }

                return ($this->logReply)($request);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return array<string, string> */
    private function query(ClientRequest $r): array
    {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return $q;
    }

    /** @return list<array<string, mixed>> */
    private function spool(): array
    {
        $out = [];
        foreach (glob($this->tmp.'/spool/*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $out[] = json_decode($line, true);
            }
        }

        return $out;
    }

    // ================================================================== 平台端转发

    public function test_platform_forwards_with_rewritten_headers(): void
    {
        $this->fake(1, '管理员', true);
        $resp = $this->withHeaders(self::AUTH + [
            'X-Company-Id' => '99', 'X-User-Id' => '99', 'X-Platform-Admin' => '0', 'X-Log-Gateway-Token' => 'forged', 'X-Real-Ip' => '6.6.6.6',
        ])->getJson('/api/v1/platform/logs/audit?company_id=12&action=form.*&page=2')
            ->assertOk()->assertJsonPath('code', 'OK');
        $this->assertStringContainsString('no-store', (string) $resp->headers->get('Cache-Control'));

        $this->assertCount(1, $this->logCalls);
        $r = $this->logCalls[0];
        $this->assertSame('http://log.stub/api/v1/log/admin/audit', strtok($r->url(), '?'));
        $this->assertSame(['action' => 'form.*', 'company_id' => '12', 'page' => '2'], $this->query($r));
        $this->assertSame([self::GW_TOKEN], $r->header('X-Log-Gateway-Token'));
        $this->assertSame(['1'], $r->header('X-Platform-Admin'));
        $this->assertSame(['5'], $r->header('X-User-Id'));
        $this->assertSame(['1'], $r->header('X-Company-Id'));
        $this->assertSame(['platform'], $r->header('X-Log-Scope'));
        $this->assertNotSame(['6.6.6.6'], $r->header('X-Real-Ip'));
        $this->assertSame([], $r->header('Authorization'));
    }

    public function test_platform_relays_validation_errors_and_hides_token_errors(): void
    {
        $this->fake();
        $this->logReply = fn () => Http::response(['code' => 'LOG_RANGE_TOO_WIDE', 'message' => '单次最多查 90 天', 'data' => null], 422);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/login?from=2020-01-01')->assertStatus(422)->assertJsonPath('code', 'LOG_RANGE_TOO_WIDE');
        $this->logReply = fn () => Http::response(['code' => 'LOG_FORBIDDEN', 'message' => 'x', 'data' => null], 403);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/login')->assertStatus(503)->assertJsonPath('code', 'LOG_UNAVAILABLE');
        $this->logReply = null;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/login')->assertStatus(503)->assertJsonPath('code', 'LOG_UNAVAILABLE');
    }

    public function test_platform_forbidden_for_members_and_other_companies(): void
    {
        $this->fake(1, '企业成员', true);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/login')->assertStatus(403);
        $this->fake(12, '企业超级管理员', false);
        $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '1', 'X-Company-Id' => '1'])->getJson('/api/v1/platform/logs/login')->assertStatus(403);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', ['kind' => 'login', 'reason' => '排查', 'confirm' => true])->assertStatus(403);
        $this->assertContains($this->withHeaders(self::AUTH)->getJson('/api/v1/platform/Logs/login')->status(), [403, 404]);
        $this->assertSame([], $this->logCalls, '无权的请求一个都不该到 log-service');
    }

    public function test_requires_login(): void
    {
        Http::fake(fn () => Http::response(['message' => 'Unauthenticated.'], 401));
        $this->getJson('/api/v1/platform/logs/login')->assertStatus(401);
        $this->getJson('/api/v1/tenant/logs/login')->assertStatus(401);
    }

    public function test_disabled_404_and_unconfigured_503(): void
    {
        $this->fake();
        config(['jdy2_log_center.enabled' => false]);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/login')->assertStatus(404);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/context')->assertStatus(404);
        config(['jdy2_log_center.enabled' => true, 'jdy2_log_center.gateway_token' => '']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/login')->assertStatus(503);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/login')->assertStatus(503);
        config(['jdy2_log_center.gateway_token' => self::GW_TOKEN, 'jdy2_log_center.tenant.enabled' => false]);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/login')->assertStatus(404);
        $this->assertSame([], $this->logCalls);
    }

    public function test_bad_paths_and_methods(): void
    {
        $this->fake();
        foreach (['/api/v1/platform/logs/..%2Finternal%2Flog%2Fingest', '/api/v1/platform/logs/Audit', '/api/v1/platform/logs/a/b/c/d/e', '/api/v1/platform/logs'] as $p) {
            $this->assertContains($this->withHeaders(self::AUTH)->getJson($p)->status(), [400, 404], $p);
        }
        $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/audit', [])->assertStatus(405);
        $this->assertSame([], $this->logCalls);
    }

    // ================================================================== 企业端范围（E5）

    public function test_tenant_login_forces_company_and_clamps_free_tier_to_7_days(): void
    {
        $this->fake(12, '管理员', false);
        $this->entitlements = ['edition' => 'FREE', 'enforce' => true, 'exempt' => false, 'features' => ['f_ai_studio' => 1]];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/login?company_id=1&side=platform&user_id=9&from=2020-01-01&source=x')
            ->assertOk()->assertJsonPath('data.tier', 'basic')->assertJsonPath('data.days', 7);
        $q = $this->query($this->logCalls[0]);
        $this->assertStringEndsWith('/api/v1/log/admin/login', strtok($this->logCalls[0]->url(), '?'));
        $this->assertSame('12', $q['company_id']);
        $this->assertSame('9', $q['user_id'], '管理员可以按成员筛');
        $this->assertArrayNotHasKey('side', $q);
        $this->assertArrayNotHasKey('source', $q);
        $from = new \DateTimeImmutable($q['from']);
        $this->assertGreaterThan(time() - 7 * 86400 - 120, $from->getTimestamp(), '免费版最多回看 7 天');
        $this->assertSame(['tenant'], $this->logCalls[0]->header('X-Log-Scope'));
        $this->assertSame(['12'], $this->logCalls[0]->header('X-Company-Id'));
    }

    public function test_tenant_member_only_sees_self_and_full_tier_90_days(): void
    {
        $this->fake(12, '企业成员', false, 33);
        $this->entitlements = ['edition' => 'PRO', 'enforce' => true, 'exempt' => false, 'features' => []];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/login?user_id=9&from=2020-01-01')
            ->assertOk()->assertJsonPath('data.tier', 'full')->assertJsonPath('data.days', 90);
        $q = $this->query($this->logCalls[0]);
        $this->assertSame('33', $q['user_id'], '员工强制只看自己');
        $this->assertSame('12', $q['company_id']);
        $this->assertGreaterThan(time() - 90 * 86400 - 120, (new \DateTimeImmutable($q['from']))->getTimestamp());

        // my-login：只按本人，不限企业
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/my-login?company_id=1')->assertOk();
        $q = $this->query($this->logCalls[1]);
        $this->assertSame('33', $q['user_id']);
        $this->assertArrayNotHasKey('company_id', $q);
    }

    public function test_feature_key_wins_over_edition(): void
    {
        $this->fake(12, '管理员', false);
        $this->entitlements = ['edition' => 'PRO', 'enforce' => true, 'exempt' => false, 'features' => ['f_operation_log' => 0]];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/audit')->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
        $this->fake(12, '管理员', false);
        $this->entitlements = ['edition' => 'FREE', 'enforce' => true, 'exempt' => false, 'features' => ['f_operation_log' => 1]];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/audit')->assertOk();
        // 计费不强制 / billing 不通：按完整版（D11 fail-open）
        $this->fake(12, '管理员', false);
        $this->entitlements = null;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/context')->assertOk()->assertJsonPath('data.tier', 'full');
    }

    public function test_tenant_audit_free_is_403_and_full_forces_scope(): void
    {
        $this->fake(12, '管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/audit')->assertStatus(403)
            ->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN')->assertJsonPath('data.feature', 'operationLog');
        $this->assertSame([], $this->logCalls);

        $this->fake(12, '管理员', false);
        $this->entitlements = ['edition' => 'BASIC', 'enforce' => true, 'exempt' => false, 'features' => []];
        $this->logReply = fn () => Http::response(['code' => 'OK', 'data' => ['items' => [
            ['id' => 1, 'at' => '2026-12-08T10:00:00.000+08:00', 'source' => 'gateway', 'actor_company_id' => 12, 'acting_as' => null, 'module' => 'form', 'action' => 'form.update', 'ip' => '1.2.3.4'],
        ], 'page' => 1, 'per_page' => 20, 'total' => 1]], 200);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/audit?side=platform&level=1&module=form')
            ->assertOk()->assertJsonPath('data.items.0.action', 'form.update')->assertJsonMissingPath('data.items.0.source');
        $q = $this->query($this->logCalls[0]);
        $this->assertSame(['12', 'tenant', 'form'], [$q['company_id'], $q['side'], $q['module']]);
        $this->assertArrayNotHasKey('level', $q);
        $this->assertSame('/api/v1/log/admin/audit', parse_url($this->logCalls[0]->url(), PHP_URL_PATH));
    }

    public function test_platform_ops_super_only_and_masked(): void
    {
        $this->entitlements = ['edition' => 'PRO', 'enforce' => true, 'exempt' => false, 'features' => []];
        $this->fake(12, '管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/platform-ops')->assertStatus(403)->assertJsonPath('code', 'TENANT_LOG_FORBIDDEN');

        $this->fake(12, '企业超级管理员', false);
        $this->logReply = fn () => Http::response(['code' => 'OK', 'data' => ['items' => [
            ['id' => 7, 'at' => 'x', 'actor_user_id' => 3, 'actor_name' => '张三丰', 'actor_company_id' => 1, 'ip' => '10.0.0.1', 'ua' => 'UA', 'diff' => ['a' => 1],
                'module' => 'customer', 'action' => 'customer.view_detail', 'level' => 2, 'result' => 'success', 'reason' => '回访'],
        ], 'total' => 1]], 200);
        $resp = $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/platform-ops')->assertOk()
            ->assertJsonPath('data.items.0.actor_display', '平台客服 张*');
        $item = $resp->json('data.items.0');
        foreach (['actor_user_id', 'actor_name', 'ip', 'ua', 'diff', 'actor_company_id'] as $k) {
            $this->assertArrayNotHasKey($k, $item, $k);
        }
        $q = $this->query($this->logCalls[0]);
        $this->assertSame(['12', 'platform', '2'], [$q['company_id'], $q['side'], $q['level']]);
    }

    public function test_tenant_context(): void
    {
        $this->fake(12, '企业超级管理员', false);
        $this->entitlements = ['edition' => 'FREE', 'enforce' => true, 'exempt' => false, 'features' => []];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/context')->assertOk()
            ->assertJsonPath('data.tier', 'basic')->assertJsonPath('data.is_super', true)
            ->assertJsonPath('data.can.operation', false)->assertJsonPath('data.can.delegation', true)->assertJsonPath('data.can.export', false);
        $this->fake(1, '企业成员', true);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/context')->assertOk()
            ->assertJsonPath('data.tier', 'full')->assertJsonPath('data.can.login_all', false)->assertJsonPath('data.can.export', false);
    }

    public function test_tenant_range_helper(): void
    {
        [$from, $to] = LogCenterGateway::tenantRange(['from' => '2000-01-01 00:00:00', 'to' => '2099-01-01'], 7);
        $this->assertLessThanOrEqual(time() + 1, (new \DateTimeImmutable($to))->getTimestamp());
        $this->assertGreaterThan(time() - 7 * 86400 - 5, (new \DateTimeImmutable($from))->getTimestamp());
        [$from, $to] = LogCenterGateway::tenantRange(['to' => '2001-01-01'], 7);
        $this->assertSame($from, $to, '整段在可查范围外 → 空窗口');
        $this->assertArrayHasKey('error', LogCenterGateway::tenantRange(['from' => 'not a time at all'], 7));
    }

    // ================================================================== 导出

    private function exportReply(int $total): void
    {
        $this->logReply = function (ClientRequest $r) use ($total) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $page = (int) ($q['page'] ?? 1);
            $per = (int) ($q['per_page'] ?? 20);
            $items = [];
            for ($i = ($page - 1) * $per; $i < min($total, $page * $per); $i++) {
                $items[] = ['id' => $i + 1, 'at' => '2026-12-08T10:00:00.000+08:00', 'user_id' => 5, 'company_id' => 12, 'account_masked' => $i === 0 ? '=cmd|calc' : '138****0000',
                    'result' => 'success', 'ip' => '1.2.3.4', 'source' => 'gateway', 'actor_name' => '李四', 'module' => 'm', 'action' => 'a', 'level' => 2];
            }

            return Http::response(['code' => 'OK', 'data' => ['items' => $items, 'page' => $page, 'per_page' => $per, 'total' => $total]], 200);
        };
    }

    public function test_platform_export_requires_l2_and_runs_async(): void
    {
        $this->fake(1, '管理员', true);
        $this->exportReply(150);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', ['kind' => 'login', 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'LOG_EXPORT_REASON_REQUIRED');
        $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', ['kind' => 'login', 'reason' => '排查登录异常'])
            ->assertStatus(422)->assertJsonPath('code', 'LOG_EXPORT_CONFIRM_REQUIRED');
        $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', ['kind' => 'sys', 'reason' => '排查', 'confirm' => true])
            ->assertStatus(422);
        $this->assertSame([], $this->logCalls);

        $resp = $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', [
            'kind' => 'login', 'reason' => '排查登录异常', 'confirm' => true,
            'filters' => ['company_id' => '12', 'account' => '13800001111', 'evil' => 'x', 'from' => '2026-12-01 00:00:00'],
        ])->assertStatus(202)->assertJsonPath('data.kind', 'login');
        $id = (string) $resp->json('data.id');
        $this->assertTrue(LogCenterExport::validId($id));

        // 探测 1 次 + 150 行 / 每页 100 = 2 页
        $this->assertCount(3, $this->logCalls);
        $q = $this->query($this->logCalls[1]);
        $this->assertSame(['12', '13800001111', '1', '100'], [$q['company_id'], $q['account'], $q['page'], $q['per_page']]);
        $this->assertArrayNotHasKey('evil', $q);
        $this->assertSame([$id], $this->logCalls[1]->header('X-Log-Export-Job'));

        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/exports/'.$id)->assertOk()
            ->assertJsonPath('data.status', 'done')->assertJsonPath('data.rows', 150)->assertJsonPath('data.filters.account', '138****1111');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/exports')->assertOk()->assertJsonPath('data.items.0.id', $id);

        $dl = $this->withHeaders(self::AUTH)->get('/api/v1/platform/logs/exports/'.$id.'/download');
        $dl->assertOk();
        $csv = (string) file_get_contents(LogCenterExport::csvPath($id));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('导出人ID', $csv);
        $this->assertStringContainsString("'=cmd|calc", $csv, '公式注入加引号');
        $this->assertSame(151, count(array_filter(explode("\n", trim($csv)))));

        $actions = array_column(array_filter($this->spool(), fn ($r) => ($r['module'] ?? '') === 'log'), 'action');
        $this->assertContains('log.export_request', $actions);
        $this->assertContains('log.export_download', $actions);
        $req = array_values(array_filter($this->spool(), fn ($r) => ($r['action'] ?? '') === 'log.export_request'))[0];
        $this->assertSame(2, $req['level']);
        $this->assertSame('platform', $req['side']);
        $this->assertStringNotContainsString('13800001111', json_encode($req), '审计里账号只留掩码');

        // 别人看不到、下不了
        $this->fake(1, '管理员', true, 6);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/exports/'.$id)->assertStatus(404);
        $this->withHeaders(self::AUTH)->get('/api/v1/platform/logs/exports/'.$id.'/download')->assertStatus(404);
    }

    public function test_export_truncates_at_max_rows_and_busy_limit(): void
    {
        $this->fake(1, '管理员', true);
        config(['jdy2_log_center.export.max_rows' => 100]);
        $this->exportReply(250);
        $id = (string) $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', ['kind' => 'audit', 'reason' => '对账', 'confirm' => true])
            ->assertStatus(202)->json('data.id');
        $job = LogCenterExport::find($id);
        $this->assertSame(['done', 100, true], [$job['status'], $job['rows'], $job['truncated']]);

        // 有 2 个在跑的就不让再建
        foreach ([1, 2] as $_) {
            LogCenterExport::create(['scope' => 'platform', 'kind' => 'login', 'endpoint' => 'login', 'query' => [], 'owner_user_id' => 5, 'company_id' => 0, 'actor' => []]);
        }
        $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', ['kind' => 'login', 'reason' => '对账', 'confirm' => true])
            ->assertStatus(429)->assertJsonPath('code', 'LOG_EXPORT_BUSY');
    }

    public function test_export_failure_marks_failed(): void
    {
        $this->fake(1, '管理员', true);
        $n = 0;
        $this->logReply = function () use (&$n) {
            $n++;

            return $n === 1
                ? Http::response(['code' => 'OK', 'data' => ['items' => [], 'total' => 500]], 200)
                : Http::response('down', 502);
        };
        $id = (string) $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/logs/exports', ['kind' => 'events', 'reason' => '对账', 'confirm' => true])
            ->assertStatus(202)->json('data.id');
        $job = LogCenterExport::find($id);
        $this->assertSame('failed', $job['status']);
        $this->assertFileDoesNotExist(LogCenterExport::csvPath($id));
        $this->withHeaders(self::AUTH)->get('/api/v1/platform/logs/exports/'.$id.'/download')->assertStatus(409);
    }

    public function test_tenant_export_rules(): void
    {
        // 免费版不能导出
        $this->fake(12, '企业超级管理员', false);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/tenant/logs/exports', ['kind' => 'login', 'reason' => '自查', 'confirm' => true])
            ->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
        // 员工不能导出
        $this->entitlements = ['edition' => 'PRO', 'enforce' => true, 'exempt' => false, 'features' => []];
        $this->fake(12, '企业成员', false);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/tenant/logs/exports', ['kind' => 'login', 'reason' => '自查', 'confirm' => true])->assertStatus(403);
        // 管理员不能导出平台操作记录
        $this->fake(12, '管理员', false);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/tenant/logs/exports', ['kind' => 'platform-ops', 'reason' => '自查', 'confirm' => true])->assertStatus(403);

        // 超管导出平台操作记录：条件被强制、文件里操作人打码
        $this->fake(12, '企业超级管理员', false);
        $this->exportReply(3);
        $id = (string) $this->withHeaders(self::AUTH)->postJson('/api/v1/tenant/logs/exports', [
            'kind' => 'platform-ops', 'reason' => '自查', 'confirm' => true, 'filters' => ['company_id' => 1, 'side' => 'tenant'],
        ])->assertStatus(202)->json('data.id');
        $q = $this->query($this->logCalls[1]);
        $this->assertSame(['12', 'platform', '2'], [$q['company_id'], $q['side'], $q['level']]);
        $csv = (string) file_get_contents(LogCenterExport::csvPath($id));
        $this->assertStringContainsString('平台客服 李*', $csv);
        $this->assertStringNotContainsString('1.2.3.4', $csv);
        $req = array_values(array_filter($this->spool(), fn ($r) => ($r['action'] ?? '') === 'log.export_request'))[0];
        $this->assertSame(['tenant', 12], [$req['side'], $req['company_id']]);

        // 别的企业（同一个用户号）看不到
        $this->fake(13, '企业超级管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/exports/'.$id)->assertStatus(404);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/tenant/logs/exports')->assertOk()->assertJsonPath('data.total', 0);
        // 平台端也看不到企业端的任务
        $this->fake(1, '企业超级管理员', true);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/logs/exports/'.$id)->assertStatus(404);
    }

    public function test_csv_cell_escaping(): void
    {
        $this->assertSame("'=1+1", LogCenterExport::cell('=1+1'));
        $this->assertSame("'-2", LogCenterExport::cell('-2'));
        $this->assertSame('{"a":"中"}', LogCenterExport::cell(['a' => '中']));
        $this->assertSame('', LogCenterExport::cell(null));
        $this->assertSame('3', LogCenterExport::cell(3));
    }

    // ================================================================== 菜单

    private function menuRequest(int $companyId, string $identity): Request
    {
        $request = Request::create('/api/v1/users/menu', 'GET');
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', 5);
        $request->attributes->set('jdy2_me', ['user_id' => 5, 'company_id' => $companyId, 'identity' => $identity]);

        return $request;
    }

    private function runMenu(int $companyId, string $identity, array $menus): array
    {
        GatewayIdentity::flushMemo();

        return (new InjectLogCenterMenu)->handle($this->menuRequest($companyId, $identity), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
    }

    public function test_menu_injection_by_role(): void
    {
        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        Cache::put('company_subscription_snapshot:12', ['is_platform' => false], 60);
        $menus = [['routeKey' => 'home'], ['routeKey' => 'org-permission', 'children' => []], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_customer-manage']]], ['routeKey' => 'user-center']];

        $out = $this->runMenu(1, '管理员', $menus);
        $this->assertSame(['home', 'org-permission', 'org-security', 'platform-manage', 'user-center'], array_column($out, 'routeKey'));
        $this->assertSame(['org-security_login-log', 'org-security_operation-log'], array_column($out[2]['children'], 'routeKey'));
        $this->assertSame(array_merge(['platform-manage_customer-manage'], array_column(InjectLogCenterMenu::ITEMS, 'routeKey')), array_column($out[3]['children'], 'routeKey'));
        $again = $this->runMenu(1, '管理员', $out);
        $this->assertSame($out, $again, '再过一遍不重复');

        $out = $this->runMenu(12, '企业超级管理员', $menus);
        $this->assertSame(['org-security_login-log', 'org-security_operation-log', 'org-security_platform-ops', 'org-security_delegation-ops'], array_column($out[2]['children'], 'routeKey'));
        $this->assertSame([['routeKey' => 'platform-manage_customer-manage']], $out[3]['children'], '非平台企业不加平台项');

        $this->assertSame($menus, $this->runMenu(12, '企业成员', $menus), '员工不下发');
        $this->assertSame($menus, $this->runMenu(1, '企业成员', $menus));

        config(['jdy2_log_center.tenant.enabled' => false]);
        $this->assertSame(['home', 'org-permission', 'platform-manage', 'user-center'], array_column($this->runMenu(1, '管理员', $menus), 'routeKey'));
        config(['jdy2_log_center.tenant.enabled' => true, 'jdy2_log_center.gateway_token' => '']);
        $this->assertSame($menus, $this->runMenu(1, '管理员', $menus), '没配口令整块不下发');
    }

    public function test_menu_grouped_into_g_audit(): void
    {
        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        $out = $this->runMenu(1, '企业超级管理员', [['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_customer-manage']]]]);
        $conf = config('jdy2_platform_menu');
        $conf['enabled'] = true;
        $grouped = Jdy2PlatformMenuGrouper::group($out, $conf);
        $pm = array_values(array_filter($grouped, fn ($n) => ($n['routeKey'] ?? '') === 'platform-manage'))[0]['children'];
        $g = array_values(array_filter($pm, fn ($n) => ($n['routeKey'] ?? '') === 'platform-manage_g-audit'));
        $this->assertCount(1, $g);
        $this->assertSame(array_column(InjectLogCenterMenu::ITEMS, 'routeKey'), array_column($g[0]['children'], 'routeKey'));
        $this->assertEmpty(array_filter($pm, fn ($n) => ($n['routeKey'] ?? '') === 'platform-manage_g-other'));
    }

    public function test_menu_injector_order_and_routes_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $check = function () use ($router): void {
            $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
            $i = array_search(InjectLogCenterMenu::class, $api, true);
            $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
            $this->assertNotFalse($i);
            $this->assertCount(1, array_keys($api, InjectLogCenterMenu::class, true));
            $this->assertNotFalse($g);
            $this->assertGreaterThan($g, $i, '先注入、后分组');
        };
        $check();
        Jdy2AdminMenuServiceProvider::place($router);
        $check();
        LogCenterBridgeServiceProvider::place($router);
        $check();

        $uris = [];
        foreach ($router->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/platform/logs') || str_starts_with($route->uri(), 'api/v1/tenant/logs')) {
                $uris[] = $route->uri();
                $this->assertContains('users.service.token.auth', $route->gatherMiddleware(), $route->uri());
            }
        }
        $this->assertContains('api/v1/platform/logs/{path?}', $uris);
        $this->assertContains('api/v1/tenant/logs/{kind}', $uris);
        $this->assertCount(11, $uris);
    }
}
