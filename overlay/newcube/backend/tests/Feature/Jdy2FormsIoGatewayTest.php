<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（第四波 Z1 Excel 导入导出）：网关入口只算权限头 + 转发 + 审计。
 * 跑法（网关目录）：php vendor/bin/phpunit tests/Feature/Jdy2FormsIoGatewayTest.php
 * 全部 Http::fake：users / company / forms 都是假的，不连库；审计写到临时 spool 目录。
 */
class Jdy2FormsIoGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 9|io-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> */
    private array $calls = [];

    private int $effectiveStatus = 200;

    /** @var array<string, mixed> */
    private array $effective = ['can_create' => true, 'can_read' => true, 'can_mutate' => true, 'data_scope' => 'manage_own', 'created_by_user_ids' => [5]];

    /** @var list<int> */
    private array $designable = [];

    private string $maintain = 'edit';

    private int $formsStatus = 200;

    private string $spool = '';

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
        Cache::flush();
        $this->spool = sys_get_temp_dir().'/jdy2-z1-spool-'.bin2hex(random_bytes(4));
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.billing_enforce' => false,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_log.enabled' => true,
            'jdy2_log.spool_dir' => $this->spool,
        ]);
        Http::fake(function (ClientRequest $request) {
            $this->calls[] = $request;
            $url = $request->url();
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业成员', 'company_status' => 'active'], 200);
            }
            if (str_contains($url, '/internal/jdy2/forms/definition-scope')) {
                $def = (int) ($request->data()['definition_id'] ?? 0);

                return $def === 900 ? Http::response(['system_id' => 3, 'column_id' => 31], 200) : Http::response(['message' => 'definition_id not found'], 404);
            }
            if (str_contains($url, '/publish/effective-access')) {
                return $this->effectiveStatus === 200
                    ? Http::response($this->effective, 200)
                    : Http::response(['message' => 'no'], $this->effectiveStatus);
            }
            if (str_contains($url, 'company.stub/api/v1/form-designer/maintain-access')) {
                return Http::response(['access' => $this->maintain], 200);
            }
            if (str_contains($url, 'company.stub/api/v1/system-apps/designable')) {
                return Http::response(['items' => array_map(static fn (int $id): array => ['id' => $id], $this->designable)], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/instances/')) {
                if ($this->formsStatus !== 200) {
                    return Http::response(['code' => 'FORM_EXPORT_DENIED', 'message' => '这张表单只允许管理员导出'], $this->formsStatus);
                }
                if (str_contains($url, '/export')) {
                    return Http::response(['code' => 'OK', 'data' => ['job_id' => 4, 'total' => 2, 'items' => [['root_values' => ['name' => '机密客户']]],
                        'form_title' => '客户', 'file_base' => '客户', 'filter_summary' => '视图：全部', 'system_id' => 3, 'column_id' => 31]], 200);
                }
                if (str_contains($url, '/import/finish')) {
                    return Http::response(['code' => 'OK', 'data' => ['job' => ['id' => 8, 'status' => 'done', 'total_rows' => 3, 'created_count' => 2,
                        'updated_count' => 0, 'skipped_count' => 1, 'failed_count' => 0], 'form_title' => '客户', 'system_id' => 3, 'column_id' => 31]], 200);
                }
                if (str_contains($url, '/io-settings') && $request->method() === 'PUT') {
                    return Http::response(['code' => 'OK', 'data' => ['export_scope' => 'readers', 'before' => 'admins', 'system_id' => 3, 'column_id' => 31, 'form_title' => '客户']], 200);
                }

                return Http::response(['code' => 'OK', 'data' => ['job_id' => 8]], 200);
            }
            if (str_contains($url, 'company.stub') || str_contains($url, 'billing.stub')) {
                return Http::response(['ok' => true, 'is_platform' => false, 'status' => 'active', 'readonly' => false], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    protected function tearDown(): void
    {
        if ($this->spool !== '' && is_dir($this->spool)) {
            foreach (glob($this->spool.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->spool);
        }
        parent::tearDown();
    }

    /** @return list<ClientRequest> */
    private function formsCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (ClientRequest $r): bool => str_contains($r->url(), 'forms.stub/api/v1/forms/instances/')));
    }

    /** @return list<array<string, mixed>> */
    private function audits(bool $all = false): array
    {
        $out = [];
        foreach (glob($this->spool.'/*') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $j = json_decode($line, true);
                // 网关通用审计（http.*）也会记一条；这里只看本包写的 forms.*，$all 时全部
                if (is_array($j) && ($all || str_starts_with((string) ($j['action'] ?? ''), 'forms.'))) {
                    $out[] = $j;
                }
            }
        }

        return $out;
    }

    public function test_requires_login(): void
    {
        $this->postJson('/api/v1/forms/instances/export', ['definition_id' => 900])->assertStatus(401);
        $this->getJson('/api/v1/forms/instances/io-settings?definition_id=900')->assertStatus(401);
        $this->assertSame([], $this->formsCalls());
    }

    public function test_forwards_with_access_headers_of_real_column_and_strips_client_admin_header(): void
    {
        $r = $this->withHeaders(self::AUTH + ['X-Company-Id' => '99', 'X-Jdy2-Io-Admin' => '1', 'X-Form-Can-Read' => '1'])
            ->postJson('/api/v1/forms/instances/import/preview', ['definition_id' => 900, 'system_id' => 3, 'column_id' => 32, 'rows' => [['row_no' => 2, 'values' => ['a' => 'b']]], 'dedupe_mode' => 'skip']);
        $r->assertOk();
        $calls = $this->formsCalls();
        $this->assertCount(1, $calls);
        $c = $calls[0];
        $this->assertSame('1', $c->header('X-Form-Access-Enforce')[0] ?? null);
        $this->assertSame('5', $c->header('X-Form-Created-By-In')[0] ?? null);
        $this->assertSame('12', $c->header('X-Company-Id')[0] ?? null);
        $this->assertSame('0', $c->header('X-Jdy2-Io-Admin')[0] ?? null, '客户端自带的管理员头不能透传');
        $this->assertSame(31, $c->data()['column_id'] ?? null);
        $this->assertSame(900, $c->data()['definition_id'] ?? null);
        $this->assertSame('b', $c->data()['rows'][0]['values']['a'] ?? null);
    }

    public function test_designer_of_the_system_is_admin(): void
    {
        $this->designable = [3];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/io-settings?definition_id=900')->assertOk();
        $this->assertSame('1', $this->formsCalls()[0]->header('X-Jdy2-Io-Admin')[0] ?? null);
    }

    public function test_missing_definition_or_unknown_definition_is_rejected(): void
    {
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/export', ['system_id' => 3, 'column_id' => 31])->assertStatus(422);
        $r = $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/export', ['definition_id' => 901, 'system_id' => 3, 'column_id' => 31]);
        $this->assertContains($r->status(), [403, 404, 422]);
        $this->assertSame([], $this->formsCalls());
    }

    public function test_no_column_access_is_denied_before_forms(): void
    {
        $this->effectiveStatus = 403;
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/export', ['definition_id' => 900])->assertForbidden();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/import/start', ['definition_id' => 900, 'file_name' => 'a', 'total_rows' => 1, 'dedupe_mode' => 'skip'])->assertForbidden();
        $this->assertSame([], $this->formsCalls());
    }

    public function test_export_audit_has_counts_but_no_data(): void
    {
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/export', ['definition_id' => 900, 'keyword' => '机密'])
            ->assertOk()->assertJsonPath('data.total', 2);
        $a = $this->audits();
        $this->assertCount(1, $a);
        $this->assertSame('forms.export', $a[0]['action']);
        $this->assertSame(2, (int) $a[0]['level']);
        $this->assertSame('3:31', $a[0]['target_id']);
        $this->assertSame(2, $a[0]['diff']['rows']);
        $raw = json_encode($this->audits(true), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('机密', (string) $raw);
    }

    public function test_denied_export_is_audited(): void
    {
        $this->formsStatus = 403;
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/export', ['definition_id' => 900])->assertForbidden();
        $a = $this->audits();
        $this->assertCount(1, $a);
        $this->assertSame('denied', $a[0]['result']);
    }

    public function test_import_start_finish_and_scope_change_are_audited(): void
    {
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/import/start', ['definition_id' => 900, 'file_name' => 'a.xlsx', 'total_rows' => 3, 'dedupe_mode' => 'skip'])->assertOk();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/import/commit', ['definition_id' => 900, 'job_id' => 8, 'batch_no' => 1, 'rows' => []])->assertOk();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/import/finish', ['definition_id' => 900, 'job_id' => 8])->assertOk();
        $this->withHeaders(self::AUTH)->putJson('/api/v1/forms/instances/io-settings', ['definition_id' => 900, 'export_scope' => 'readers'])->assertOk();
        $this->withHeaders(self::AUTH)->putJson('/api/v1/forms/instances/io-settings', ['definition_id' => 900, 'export_scope' => 'everyone'])->assertStatus(422);
        $actions = array_map(static fn (array $a): string => $a['action'].':'.($a['diff']['stage'] ?? ''), $this->audits());
        sort($actions);
        $this->assertSame(['forms.export_scope_change:', 'forms.import:finish', 'forms.import:start'], $actions);
    }

    /** S05-11：只能查看设计的管理员不能改「谁能导出」 */
    public function test_export_scope_needs_designer_edit_right(): void
    {
        $this->maintain = 'view';
        $this->withHeaders(self::AUTH)->putJson('/api/v1/forms/instances/io-settings', ['definition_id' => 900, 'export_scope' => 'readers'])->assertForbidden();
        $this->assertSame([], $this->formsCalls());
    }

    public function test_delegated_partner_session_is_refused(): void
    {
        $this->app['router']->pushMiddlewareToGroup('api', \Tests\Feature\Jdy2FormsIoFakeDelegate::class);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/export', ['definition_id' => 900])
            ->assertStatus(403)->assertJsonPath('code', 'DELEGATION_IO_UNSUPPORTED');
        $this->assertSame([], $this->formsCalls());
    }

    public function test_forms_unavailable_is_502(): void
    {
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'forms.stub/api/v1/forms/instances/export')) {
                throw new \Illuminate\Http\Client\ConnectionException('down');
            }
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业成员', 'company_status' => 'active'], 200);
            }
            if (str_contains($url, '/internal/jdy2/forms/definition-scope')) {
                return Http::response(['system_id' => 3, 'column_id' => 31], 200);
            }
            if (str_contains($url, '/publish/effective-access')) {
                return Http::response($this->effective, 200);
            }
            if (str_contains($url, 'designable')) {
                return Http::response(['items' => []], 200);
            }

            return Http::response(['ok' => true, 'status' => 'active', 'readonly' => false], 200);
        });
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/export', ['definition_id' => 900])->assertStatus(502);
    }
}

/** 测试用：模拟 Jdy2DelegationGuard 给请求打上委托身份 */
class Jdy2FormsIoFakeDelegate
{
    public function handle(\Illuminate\Http\Request $request, \Closure $next): mixed
    {
        $request->attributes->set('jdy2_delegate', ['partner_id' => 1]);

        return $next($request);
    }
}
