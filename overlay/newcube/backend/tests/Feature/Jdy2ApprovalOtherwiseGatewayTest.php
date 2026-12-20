<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** jdy2 overlay（P4）：卡住的单据谁能看谁能处理；打印模板增删改要维护权限；新系统加进本人范围并记审计 */
class Jdy2ApprovalOtherwiseGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|p4', 'Accept' => 'application/json'];

    private string $maintain = 'edit';

    private int $claimStatus = 200;

    private bool $granted = true;

    private int $createStatus = 201;

    /** @var list<ClientRequest> */
    private array $writes = [];

    private string $spool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spool = sys_get_temp_dir().'/p4-spool-'.uniqid();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.workflow_url' => 'http://workflow.stub', 'atomic.print_url' => 'http://print.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_delegation.design_lock' => false,
            'jdy2_log.enabled' => true, 'jdy2_log.spool_dir' => $this->spool,
        ]);
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        (new \App\Providers\Jdy2DataPlaneGuardServiceProvider($this->app))->boot();
        Http::fake(function (ClientRequest $r) {
            $url = $r->url();
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'company_status' => 'active']);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active', 'exempt' => true]);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'admin', 'perm_keys' => []]);
            }
            if (str_contains($url, '/form-designer/maintain-access')) {
                return Http::response(['access' => $this->maintain]);
            }
            if (str_contains($url, '/system-apps/designable') || str_contains($url, '/system-apps/accessible')) {
                return Http::response([['id' => 1]]);
            }
            if ($r->method() !== 'GET') {
                $this->writes[] = $r;
            }
            if (str_contains($url, '/claim-build-scope')) {
                return Http::response(['granted' => $this->granted, 'group_id' => 4], $this->claimStatus);
            }
            if ($r->method() === 'POST' && str_ends_with($url, '/api/v1/system-apps')) {
                return Http::response(['id' => 77, 'name' => 'n'], $this->createStatus);
            }

            return Http::response(['id' => 3, 'items' => []]);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->spool);
        parent::tearDown();
    }

    private function audits(): array
    {
        $lines = [];
        foreach (glob($this->spool.'/*.jsonl') ?: [] as $f) {
            foreach (file($f) ?: [] as $l) {
                $lines[] = json_decode($l, true);
            }
        }

        return $lines;
    }

    public function test_stuck_needs_maintain_and_scope_for_read_and_write(): void
    {
        $get = fn (int $s) => $this->getJson("/api/v1/approval-flows/stuck?system_id={$s}&column_id=7", self::AUTH);
        $post = fn (int $s) => $this->postJson('/api/v1/approval-flows/stuck/9/resolve', ['system_id' => $s, 'action' => 'return'], self::AUTH);
        $get(1)->assertOk();
        $post(1)->assertOk();
        $get(2)->assertStatus(403);
        $post(2)->assertStatus(403);
        $this->maintain = 'none';
        $get(1)->assertStatus(403);
        $post(1)->assertStatus(403);
        $this->assertCount(1, $this->writes);
        $this->assertSame(['12', '5'], [$this->writes[0]->header('X-Company-Id')[0], $this->writes[0]->header('X-User-Id')[0]]);
        $this->getJson('/api/v1/approval-flows/stuck?system_id=1&column_id=7')->assertStatus(401);
    }

    public function test_human_enable_asks_for_the_coverage_check(): void
    {
        $this->postJson('/api/v1/approval-flows/3/enable', ['system_id' => 1], self::AUTH)->assertOk();
        $this->assertSame(['1'], $this->writes[0]->header('X-Jdy2-Flow-Check'));
    }

    public static function printWrites(): array
    {
        return ['新建' => ['POST', 'print-templates'], '修改' => ['PUT', 'print-templates/3'], '删除' => ['DELETE', 'print-templates/3'], '设默认' => ['PUT', 'print-templates/3/default']];
    }

    /** 旧代码会失败 */
    #[DataProvider('printWrites')]
    public function test_print_template_write_needs_maintain(string $method, string $path): void
    {
        $send = fn () => $this->json($method, '/api/v1/'.$path, ['system_id' => 1, 'column_id' => 7, 'name' => 'x', 'data' => ['a' => 1]], self::AUTH + ['X-System-Id' => '1']);
        $send()->assertSuccessful();
        $this->maintain = 'none';
        Cache::flush();
        $send()->assertStatus(403)->assertJsonPath('message', '没有表单设计器维护权限');
        $this->assertCount(1, $this->writes);
    }

    public function test_print_template_read_does_not_need_maintain(): void
    {
        $this->maintain = 'none';
        $this->getJson('/api/v1/print-templates?column_id=7', self::AUTH + ['X-System-Id' => '1'])->assertSuccessful();
        $this->postJson('/api/v1/print-templates/3/export', [], self::AUTH + ['X-System-Id' => '1'])->assertSuccessful();
    }

    /** 旧代码会失败 */
    public function test_new_system_is_claimed_with_the_id_from_the_response_only(): void
    {
        $this->postJson('/api/v1/system-apps', ['name' => 'n', 'id' => 1, 'system_app_id' => 1], self::AUTH)->assertStatus(201)->assertJsonPath('id', 77);
        $this->assertCount(2, $this->writes);
        $this->assertStringEndsWith('/internal/jdy2/system-apps/77/claim-build-scope', $this->writes[1]->url());
        $log = array_values(array_filter($this->audits(), fn ($a) => ($a['action'] ?? '') === 'system.scope_auto_add'));
        $this->assertCount(1, $log);
        $this->assertSame(['77', 5, 'success', 4], [$log[0]['target_id'], $log[0]['actor_user_id'], $log[0]['result'], $log[0]['diff']['group_id']]);
    }

    public function test_claim_failure_keeps_the_new_system_and_is_audited(): void
    {
        $this->claimStatus = 500;
        $this->postJson('/api/v1/system-apps', ['name' => 'n'], self::AUTH)->assertStatus(201);
        $this->assertSame(['fail'], array_column(array_filter($this->audits(), fn ($a) => ($a['action'] ?? '') === 'system.scope_auto_add'), 'result'));
    }

    public function test_no_claim_when_creation_failed_and_no_audit_when_not_needed(): void
    {
        $this->createStatus = 409;
        $this->postJson('/api/v1/system-apps', ['name' => 'n'], self::AUTH)->assertStatus(409);
        $this->assertCount(1, $this->writes);
        $this->createStatus = 201;
        $this->granted = false;
        $this->postJson('/api/v1/system-apps', ['name' => 'n'], self::AUTH)->assertStatus(201);
        $this->assertSame([], array_filter($this->audits(), fn ($a) => ($a['action'] ?? '') === 'system.scope_auto_add'));
    }

    public function test_claim_endpoint_is_not_reachable_from_outside(): void
    {
        $this->postJson('/api/v1/internal/jdy2/system-apps/1/claim-build-scope', [], self::AUTH)->assertStatus(404);
        $this->assertSame([], $this->writes);
    }
}
