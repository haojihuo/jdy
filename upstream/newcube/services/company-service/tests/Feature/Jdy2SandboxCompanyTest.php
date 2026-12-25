<?php

namespace Tests\Feature;

use App\Domain\Companies\ProvisionDatabaseService;
use App\Models\Company;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use App\Support\Jdy2\Sandbox\SandboxDatabases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（合作伙伴 G 包）：沙箱企业建 / 销毁内部口、组织写接口关闭、平台客户列表排除。
 */
class Jdy2SandboxCompanyTest extends TestCase
{
    use RefreshDatabase;

    private Company $origin;

    /** @var list<string> */
    private array $dropped = [];

    protected function setUp(): void
    {
        parent::setUp();
        // 审计修复的 Jdy2OrgGuard（prepend，先于本守卫）在测试里连不上租户库会 503；这里只测沙箱守卫，把它关掉
        config(['services.internal.token' => 'itok', 'tenant.db_prefix' => 'jdy2_company_', 'service.platform_company_id' => 999,
            'jdy2.org_guard' => false, 'jdy2.company_write_guard' => 'off']);
        $this->origin = Company::query()->create(['name' => '客户甲', 'code' => 'CUST-1', 'status' => 'active']);
        $prov = Mockery::mock(ProvisionDatabaseService::class);
        $prov->shouldReceive('provision')->andReturnUsing(function (Company $c) {
            $c->forceFill(['provision_status' => 'ready', 'mysql_database' => 'jdy2_company_'.$c->id])->save();

            return ['status' => 'ready', 'message' => 'ok', 'company_id' => $c->id];
        });
        $this->app->instance(ProvisionDatabaseService::class, $prov);
        $dbs = Mockery::mock(SandboxDatabases::class);
        $dbs->shouldReceive('drop')->andReturnUsing(function (string $db) {
            $this->dropped[] = $db;
        });
        $dbs->shouldReceive('remaining')->andReturn([]);
        $this->app->instance(SandboxDatabases::class, $dbs);
    }

    private function h(): array
    {
        return ['X-Internal-Service-Token' => 'itok'];
    }

    private function create(int $dlg = 55): int
    {
        return (int) $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $this->origin->id, 'delegation_id' => $dlg, 'delegation_no' => 'WT2026'], $this->h())
            ->assertOk()->assertJsonPath('code', 'OK')->json('data.sandbox_company_id');
    }

    public function test_internal_token_required(): void
    {
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $this->origin->id, 'delegation_id' => 1])->assertStatus(403);
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $this->origin->id, 'delegation_id' => 1], ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/1')->assertStatus(403);
        config(['services.internal.token' => '']);
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/1', ['X-Internal-Service-Token' => ''])->assertStatus(403);
        $this->assertSame([], $this->dropped);
    }

    public function test_create_is_idempotent_and_registered(): void
    {
        $id = $this->create();
        $this->assertNotSame((int) $this->origin->id, $id);
        $this->assertSame($id, $this->create(), '同一委托单重放返回同一沙箱');
        $row = DB::table('jdy2_sandbox_companies')->where('company_id', $id)->first();
        $this->assertSame('ready', $row->status);
        $this->assertSame((int) $this->origin->id, (int) $row->parent_company_id);
        $this->assertNull($row->destroyed_at);
        $this->assertStringStartsWith('【沙箱】客户甲 · WT2026', Company::query()->find($id)->name);
        $this->assertSame(0, DB::table('company_subscriptions')->where('company_id', $id)->count(), '不建订阅');
        // 不能拿沙箱当客户企业再建沙箱；企业不存在 404
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $id, 'delegation_id' => 56], $this->h())->assertStatus(404);
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => 12345, 'delegation_id' => 57], $this->h())->assertStatus(404);
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['delegation_id' => 57], $this->h())->assertStatus(422);
    }

    public function test_destroy_only_sandboxes_and_idempotent(): void
    {
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$this->origin->id, [], $this->h())->assertStatus(404)->assertJsonPath('code', 'NOT_A_SANDBOX');
        $this->assertSame([], $this->dropped, '不是沙箱绝不删库');
        $id = $this->create();
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$id, [], $this->h())->assertOk()->assertJsonPath('data.replayed', false);
        $this->assertSame(['jdy2_company_'.$id], $this->dropped);
        $this->assertNotNull(DB::table('jdy2_sandbox_companies')->where('company_id', $id)->value('destroyed_at'));
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$id, [], $this->h())->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertCount(1, $this->dropped);
        // 销毁后同一委托单可以重建一个新沙箱
        $this->assertNotSame($id, $this->create());
    }

    public function test_org_writes_closed_in_sandbox_only(): void
    {
        $id = $this->create();
        foreach ([['post', '/api/v1/org/members'], ['post', '/api/v1/org/depts'], ['patch', '/api/v1/org/members/3'], ['put', '/api/v1/admin-perm/groups/1'],
            ['put', '/api/v1/member-menu-grants/3'], ['post', '/api/v1/weixin/config'], ['post', '/api/v1/company-cert/applications'], ['patch', '/api/v1/internal/org/avatar']] as [$m, $url]) {
            $this->json($m, $url, [], ['X-Company-Id' => (string) $id, 'X-User-Id' => '1'])->assertStatus(403)->assertJsonPath('code', 'SANDBOX_ORG_READONLY');
        }
        $this->patchJson('/api/v1/companies/'.$id, ['name' => 'x'])->assertStatus(403);
        // 读不拦；客户企业不受影响
        // 读、以及客户企业的写：直接看守卫放不放行（走到上游控制器会连租户 MySQL，测试环境没有）
        $guard = app(\App\Http\Middleware\Jdy2SandboxGuard::class);
        foreach ([['GET', $id], ['POST', $this->origin->id]] as [$method, $cid]) {
            $req = \Illuminate\Http\Request::create('/api/v1/org/members', $method, [], [], [], ['HTTP_X_COMPANY_ID' => (string) $cid, 'HTTP_X_USER_ID' => '1']);
            $passed = $guard->handle($req, fn () => response()->json(['code' => 'PASSED']));
            $this->assertSame('PASSED', json_decode((string) $passed->getContent(), true)['code'] ?? null, $method.' '.$cid);
        }
    }

    public function test_platform_lists_exclude_sandbox(): void
    {
        $id = $this->create();
        $this->putJson('/api/v1/platform/customers/'.$id.'/suspend', ['reason' => 'x'])->assertStatus(403);
        $this->postJson('/api/v1/platform/customers/'.$id.'/change-plan', [])->assertStatus(403);
        $ids = array_column((array) $this->getJson('/api/v1/platform/customers')->assertOk()->json('items'), 'company_id');
        $this->assertContains((int) $this->origin->id, $ids);
        $this->assertNotContains($id, $ids);
        $this->getJson('/api/v1/platform/customers/plan-counts')->assertOk()->assertJsonPath('total_companies', 1);
    }
}
