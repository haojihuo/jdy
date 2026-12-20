<?php

namespace Tests\Feature;

use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Delegation\DelegateMembers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（合作伙伴 F 包）：company-service 的委托范围裁剪、内部口口令、影子成员不占名额。
 */
class Jdy2DelegationCompanyTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 100;

    private const USER = 7;

    private const DLG = 55;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'itok']);
        DB::table(DelegateMembers::TABLE)->insert([
            'company_id' => self::COMPANY, 'user_id' => self::USER, 'iam_user_id' => 900, 'delegation_id' => self::DLG,
            'target_kind' => 'production', 'role' => 'data_operator',
            'scope_json' => json_encode(['systems' => [['system_id' => 11, 'mode' => 'data', 'columns' => [
                ['column_id' => 101, 'ops' => ['view']], ['column_id' => 102, 'ops' => ['view', 'create', 'update']],
            ]]]]),
            'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $migr = Mockery::mock(TenantMysqlMigrationService::class);
        $migr->shouldReceive('ensureSchema')->andReturnNull();
        $this->app->instance(TenantMysqlMigrationService::class, $migr);
    }

    /** @return array<string, string> */
    private function dh(int $delegationId = self::DLG, int $userId = self::USER, int $companyId = self::COMPANY): array
    {
        return ['X-Delegate-Id' => (string) $delegationId, 'X-User-Id' => (string) $userId, 'X-Company-Id' => (string) $companyId];
    }

    public function test_effective_access_answered_from_scope(): void
    {
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/11/columns/101/publish/effective-access')
            ->assertOk()->assertJsonPath('can_read', true)->assertJsonPath('can_create', false)->assertJsonPath('can_mutate', false)
            ->assertJsonPath('is_super_admin', false);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/11/columns/102/publish/effective-access')
            ->assertOk()->assertJsonPath('can_create', true)->assertJsonPath('can_mutate', true);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/11/columns/103/publish/effective-access')->assertStatus(403);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/12/columns/101/publish/effective-access')->assertStatus(403);
    }

    public function test_out_of_scope_systems_and_structure_writes_are_denied(): void
    {
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/12')->assertStatus(404);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/12/columns/tree')->assertStatus(403);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/12/access-members')->assertStatus(403);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/designable')->assertOk()->assertExactJson([]);
        $this->withHeaders($this->dh())->putJson('/api/v1/system-apps/11', ['name' => 'x'])->assertStatus(403);
        $this->withHeaders($this->dh())->postJson('/api/v1/system-apps/11/columns', [])->assertStatus(403);
        $this->withHeaders($this->dh())->deleteJson('/api/v1/system-apps/11')->assertStatus(403);
        $this->withHeaders($this->dh())->putJson('/api/v1/system-apps/11/access-members', [])->assertStatus(403);
        $this->withHeaders($this->dh())->postJson('/api/v1/org/members', [])->assertStatus(403);
        $this->withHeaders($this->dh())->putJson('/api/v1/admin-perm/groups/1', [])->assertStatus(403);
    }

    public function test_tree_is_trimmed_to_scope_columns(): void
    {
        $svc = Mockery::mock(SystemColumnService::class);
        $svc->shouldReceive('treeKeepingColumnIds')->once()->with(11, [101, 102])->andReturn([['id' => 101]]);
        $this->app->instance(SystemColumnService::class, $svc);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/11/columns/visible-tree')->assertOk()->assertExactJson([['id' => 101]]);
    }

    public function test_header_without_matching_member_is_rejected(): void
    {
        // 别的委托单号、别人、别家企业：都对不上登记 → 403（头本身不能提权）
        $this->withHeaders($this->dh(56))->getJson('/api/v1/system-apps/11/columns/101/publish/effective-access')->assertStatus(403);
        $this->withHeaders($this->dh(self::DLG, 8))->getJson('/api/v1/system-apps/11/columns/101/publish/effective-access')->assertStatus(403);
        $this->withHeaders($this->dh(self::DLG, self::USER, 200))->getJson('/api/v1/system-apps/11/columns/101/publish/effective-access')->assertStatus(403);
        // 到期 / 已移除
        DB::table(DelegateMembers::TABLE)->update(['expires_at' => now()->subMinute()]);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/11/columns/101/publish/effective-access')->assertStatus(403);
        DB::table(DelegateMembers::TABLE)->update(['expires_at' => now()->addDay(), 'removed_at' => now()]);
        $this->withHeaders($this->dh())->getJson('/api/v1/system-apps/11/columns/101/publish/effective-access')->assertStatus(403);
    }

    public function test_sandbox_mode_passes_reads_but_blocks_org_writes(): void
    {
        DB::table(DelegateMembers::TABLE)->update(['target_kind' => 'sandbox']);
        $this->withHeaders($this->dh())->postJson('/api/v1/org/members', [])->assertStatus(403);
        $this->withHeaders($this->dh())->deleteJson('/api/v1/system-apps/11')->assertStatus(403);
    }

    public function test_internal_endpoints_require_token(): void
    {
        config(['jdy2.internal_token_enforce' => false]);
        $this->putJson('/api/v1/internal/jdy2/delegate-members', [])->assertStatus(403);
        $this->deleteJson('/api/v1/internal/jdy2/delegate-members?company_id=1&delegation_id=1')->assertStatus(403);
        $this->getJson('/api/v1/internal/jdy2/delegate/accessible-systems')->assertStatus(403);
        $this->withHeaders(['X-Internal-Service-Token' => 'bad'])->getJson('/api/v1/internal/jdy2/delegate/visible-tree')->assertStatus(403);
        $h = ['X-Internal-Service-Token' => 'itok'];
        $this->withHeaders($h)->putJson('/api/v1/internal/jdy2/delegate-members', ['company_id' => 1])->assertStatus(422);
        $this->withHeaders($h)->getJson('/api/v1/internal/jdy2/delegate/accessible-systems?company_id=100&user_id=8&delegation_id=55')->assertStatus(404);
        $this->withHeaders($h)->getJson('/api/v1/internal/jdy2/delegate/visible-tree?company_id=100&user_id=7&delegation_id=55&system_id=12')->assertStatus(403);
    }

    public function test_sandbox_kind_requires_sandbox_company(): void
    {
        $h = ['X-Internal-Service-Token' => 'itok'];
        $body = [
            'company_id' => 300, 'delegation_id' => 1, 'target_kind' => 'sandbox', 'expires_at' => now()->addDay()->toIso8601String(),
            'scope' => ['systems' => []], 'members' => [['user_id' => 7, 'role' => 'lead']],
        ];
        // G 包的沙箱表不存在 / 企业不在表里：沙箱授权（super_admin 影子）一律拒绝落到真实企业
        $this->withHeaders($h)->putJson('/api/v1/internal/jdy2/delegate-members', $body)->assertStatus(409)->assertJsonPath('code', 'NOT_A_SANDBOX_COMPANY');
        // G 的迁移已建这张表时直接用（RefreshDatabase 会跑 overlay 迁移）；没建时按最小结构建
        if (! Schema::hasTable('jdy2_sandbox_companies')) {
            Schema::create('jdy2_sandbox_companies', function ($t) {
                $t->unsignedBigInteger('company_id');
                $t->timestamp('destroyed_at')->nullable();
            });
        }
        DB::table('jdy2_sandbox_companies')->insert(['company_id' => 400]
            + (Schema::hasColumn('jdy2_sandbox_companies', 'parent_company_id') ? ['parent_company_id' => 1, 'delegation_id' => 1] : []));
        $this->withHeaders($h)->putJson('/api/v1/internal/jdy2/delegate-members', $body)->assertStatus(409);
        $prod = ['company_id' => 400, 'target_kind' => 'production'] + $body;
        $this->withHeaders($h)->putJson('/api/v1/internal/jdy2/delegate-members', $prod)->assertStatus(409)->assertJsonPath('code', 'TARGET_KIND_MISMATCH');
    }

    public function test_shadow_members_do_not_count_toward_seat_quota(): void
    {
        config(['database.connections.tenant_mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant_mysql');
        Schema::connection('tenant_mysql')->create('iam_user', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('display_name')->nullable();
            $t->string('permission_level');
            $t->string('remark')->nullable();
            $t->integer('employment_status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        $now = now();
        DB::connection('tenant_mysql')->table('iam_user')->insert([
            ['company_id' => 1, 'user_id' => 1, 'permission_level' => 'employee', 'remark' => null, 'created_at' => $now, 'updated_at' => $now],
            ['company_id' => 1, 'user_id' => 2, 'permission_level' => 'employee', 'remark' => '老员工', 'created_at' => $now, 'updated_at' => $now],
            ['company_id' => 1, 'user_id' => 3, 'permission_level' => 'employee', 'remark' => DelegateMembers::REMARK, 'created_at' => $now, 'updated_at' => $now],
        ]);
        // 名额计数的形状（按级别 + 行锁）：影子行不算
        $this->assertSame(2, IamUser::query()->where('company_id', 1)->where('permission_level', 'employee')->lockForUpdate()->count());
        // 其余查询（按 user_id 找人、成员列表）一律看得到影子成员，否则下游权限解析会「查无此人」
        $this->assertSame(3, IamUser::query()->where('company_id', 1)->where('permission_level', 'employee')->count());
        $this->assertNotNull(IamUser::query()->where('company_id', 1)->where('user_id', 3)->lockForUpdate()->first());
    }
}
