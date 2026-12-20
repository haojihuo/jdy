<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2DelegationShadowMemberGuard;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Delegation\DelegateMembers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（委托第二批 W3，F §5 第 17 条）：
 *  - DelegateMembers::replace 全有或全无（冲突预检 + 主库 / 租户库双事务）；
 *  - 撤访问成员按系统撤，上游整表重写后也撤得掉，两张委托单共用系统时不误撤；
 *  - 客户管理员不能在组织界面编辑 / 移除影子成员，不能把影子成员拉进管理员权限组，访问成员整表替换时影子成员按委托范围保留。
 */
class Jdy2DelegationShadowMembersTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 100;

    private const T = 'tenant_mysql';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'itok', 'jdy2.internal_token_enforce' => false]);
        $migr = Mockery::mock(TenantMysqlMigrationService::class);
        $migr->shouldReceive('ensureSchema')->andReturnNull();
        $this->app->instance(TenantMysqlMigrationService::class, $migr);

        // 租户库：单独一个 sqlite 内存连接（与主库不同名 → replace 走双事务）
        config(['database.connections.'.self::T => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge(self::T);
        $s = Schema::connection(self::T);
        $s->create('iam_user', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('display_name')->nullable();
            $t->string('permission_level');
            $t->unsignedBigInteger('primary_dept_id')->nullable();
            $t->string('employee_no')->nullable();
            $t->string('email')->nullable();
            $t->string('remark')->nullable();
            $t->integer('employment_status')->default(1);
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('org_dept', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name');
            $t->integer('sort_order')->default(0);
            $t->integer('status')->default(1);
            $t->string('path')->nullable();
            $t->integer('depth')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('org_user_dept', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('iam_user_id');
            $t->unsignedBigInteger('dept_id');
            $t->boolean('is_primary')->default(false);
            $t->boolean('is_dept_head')->default(false);
            $t->timestamp('joined_at')->nullable();
            $t->timestamps();
        });
        $s->create('system_apps', function ($t) {
            $t->bigIncrements('id');
            $t->string('name');
        });
        $s->create('sys_app_access_member', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('iam_user_id');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('granted_by')->default(0);
            $t->timestamps();
        });
        $now = now();
        $root = DB::connection(self::T)->table('org_dept')->insertGetId(['company_id' => self::COMPANY, 'parent_id' => null, 'name' => '总部', 'created_at' => $now, 'updated_at' => $now]);
        DB::connection(self::T)->table('org_dept')->insert(['company_id' => self::COMPANY, 'parent_id' => $root, 'name' => DelegateMembers::DEPT_NAME, 'created_at' => $now, 'updated_at' => $now]);
        // 客户自己的正式成员 user 50
        DB::connection(self::T)->table('iam_user')->insert(['company_id' => self::COMPANY, 'user_id' => 50, 'display_name' => '客户员工', 'permission_level' => 'employee', 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @param list<array<string, mixed>> $members */
    private function body(int $dlg, array $members, array $systems = [11]): array
    {
        return [
            'company_id' => self::COMPANY, 'delegation_id' => $dlg, 'target_kind' => 'production', 'expires_at' => now()->addDay()->toIso8601String(),
            'partner_name' => '某服务商',
            'scope' => ['systems' => array_map(static fn ($s) => ['system_id' => $s, 'mode' => 'data', 'columns' => [['column_id' => $s * 10, 'ops' => ['view']]]], $systems)],
            'members' => $members,
        ];
    }

    private function putMembers(array $body)
    {
        return $this->withHeaders(['X-Internal-Service-Token' => 'itok'])->putJson('/api/v1/internal/jdy2/delegate-members', $body);
    }

    private function iamOf(int $userId): ?object
    {
        return DB::connection(self::T)->table('iam_user')->where('company_id', self::COMPANY)->where('user_id', $userId)->whereNull('deleted_at')->first();
    }

    public function test_conflict_rejects_whole_group_before_any_write(): void
    {
        // 第一个人能进、第二个人已是客户正式成员：以前第一个人会留下来（部分生效），现在整组不动
        $this->putMembers($this->body(1, [['user_id' => 7, 'role' => 'data_operator'], ['user_id' => 50, 'role' => 'data_operator']]))
            ->assertStatus(409)->assertJsonPath('code', 'MEMBER_ALREADY_IN_COMPANY')->assertJsonPath('data.user_ids', [50]);
        $this->assertSame(0, DB::table(DelegateMembers::TABLE)->count());
        $this->assertNull($this->iamOf(7));
        $this->assertSame(0, DB::connection(self::T)->table('sys_app_access_member')->count());
    }

    public function test_failure_midway_rolls_back_both_databases(): void
    {
        // 先成功进一组人，作为「改之前」的状态
        $this->putMembers($this->body(1, [['user_id' => 7, 'role' => 'data_operator']]))->assertOk();
        $before = DB::table(DelegateMembers::TABLE)->get()->toArray();
        // 第二个人的影子行写入时库报错（模拟租户库中途失败）
        DB::connection(self::T)->statement("CREATE TRIGGER boom BEFORE INSERT ON iam_user WHEN NEW.user_id = 33 BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $this->putMembers($this->body(1, [['user_id' => 8, 'role' => 'data_operator'], ['user_id' => 33, 'role' => 'data_operator']], [11, 12]))->assertStatus(503);

        // 两边都回到改之前：8 没进来、7 没被移除、7 的范围没变、没有多出访问成员
        $this->assertNull($this->iamOf(8));
        $this->assertNotNull($this->iamOf(7));
        $this->assertEquals($before, DB::table(DelegateMembers::TABLE)->get()->toArray());
        $this->assertSame([11], DB::connection(self::T)->table('sys_app_access_member')->pluck('system_app_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_access_is_revoked_by_system_even_after_upstream_rewrite(): void
    {
        $this->putMembers($this->body(1, [['user_id' => 7, 'role' => 'data_operator']], [11]))->assertOk();
        $iam = (int) $this->iamOf(7)->id;
        // 上游 PUT access-members 是整表删了重插：行 id 变了
        DB::connection(self::T)->table('sys_app_access_member')->delete();
        DB::connection(self::T)->table('sys_app_access_member')->insert(['company_id' => self::COMPANY, 'system_app_id' => 11, 'iam_user_id' => $iam, 'created_at' => now(), 'updated_at' => now()]);
        // 客户自己另给这个人开的系统 99：不在委托范围里。XC：人被移除时一并收回，免得下次委托恢复同一行时又生效
        DB::connection(self::T)->table('sys_app_access_member')->insert(['company_id' => self::COMPANY, 'system_app_id' => 99, 'iam_user_id' => $iam, 'created_at' => now(), 'updated_at' => now()]);

        $this->withHeaders(['X-Internal-Service-Token' => 'itok'])->deleteJson('/api/v1/internal/jdy2/delegate-members?company_id=100&delegation_id=1')->assertOk();
        $this->assertSame([], DB::connection(self::T)->table('sys_app_access_member')->pluck('system_app_id')->map(fn ($v) => (int) $v)->all());
        $this->assertNull($this->iamOf(7));
    }

    public function test_shared_system_survives_when_one_of_two_delegations_ends(): void
    {
        $this->putMembers($this->body(1, [['user_id' => 7, 'role' => 'data_operator']], [11]))->assertOk();
        $this->putMembers($this->body(2, [['user_id' => 7, 'role' => 'data_operator']], [11, 12]))->assertOk();
        // 第一张结束：11 仍是第二张要用的，不能撤
        $this->withHeaders(['X-Internal-Service-Token' => 'itok'])->deleteJson('/api/v1/internal/jdy2/delegate-members?company_id=100&delegation_id=1')->assertOk();
        $sys = DB::connection(self::T)->table('sys_app_access_member')->orderBy('system_app_id')->pluck('system_app_id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([11, 12], $sys);
        $this->assertNotNull($this->iamOf(7));
        // 第二张也结束：全部撤掉，影子软删
        $this->withHeaders(['X-Internal-Service-Token' => 'itok'])->deleteJson('/api/v1/internal/jdy2/delegate-members?company_id=100&delegation_id=2')->assertOk();
        $this->assertSame(0, DB::connection(self::T)->table('sys_app_access_member')->count());
        $this->assertNull($this->iamOf(7));
    }

    // ---------------------------------------------------------------- 组织界面

    private function shadowIam(): int
    {
        $this->putMembers($this->body(1, [['user_id' => 7, 'role' => 'data_operator']], [11]))->assertOk();

        return (int) $this->iamOf(7)->id;
    }

    /** 直接跑中间件，next 里把（可能被改过的）请求交回来 */
    private function guard(string $method, string $uri, array $json = [], int $company = self::COMPANY): array
    {
        $req = Request::create($uri, $method, [], [], [], ['HTTP_X_COMPANY_ID' => (string) $company, 'CONTENT_TYPE' => 'application/json'], json_encode($json));
        $seen = null;
        $resp = (new Jdy2DelegationShadowMemberGuard)->handle($req, function (Request $r) use (&$seen) {
            $seen = $r;

            return response()->json(['passed' => true]);
        });

        return [$resp->getStatusCode(), $seen, json_decode((string) $resp->getContent(), true)];
    }

    public function test_customer_cannot_edit_or_remove_shadow_member_in_org(): void
    {
        $iam = $this->shadowIam();
        $regular = (int) $this->iamOf(50)->id;
        foreach (['PATCH', 'PUT', 'DELETE'] as $m) {
            [$st, , $body] = $this->guard($m, '/api/v1/org/members/'.$iam, ['display_name' => '改名']);
            $this->assertSame(409, $st, $m);
            $this->assertSame('DELEGATE_SHADOW_MEMBER', $body['code']);
            // 正式成员照常放行（交给上游）
            $this->assertSame(200, $this->guard($m, '/api/v1/org/members/'.$regular)[0]);
        }
        // 别家企业里同号的成员不受影响；读接口不受影响
        $this->assertSame(200, $this->guard('DELETE', '/api/v1/org/members/'.$iam, [], 200)[0]);
        $this->assertSame(200, $this->guard('GET', '/api/v1/org/members/'.$iam)[0]);
        // 委托结束（登记移除）之后不再拦
        DB::table(DelegateMembers::TABLE)->update(['removed_at' => now()]);
        $this->assertSame(200, $this->guard('PATCH', '/api/v1/org/members/'.$iam)[0]);
    }

    public function test_guard_is_registered_on_the_http_kernel(): void
    {
        $iam = $this->shadowIam();
        $this->withHeaders(['X-Company-Id' => (string) self::COMPANY, 'X-User-Id' => '1'])->deleteJson('/api/v1/org/members/'.$iam)
            ->assertStatus(409)->assertJsonPath('code', 'DELEGATE_SHADOW_MEMBER');
        $this->assertNotNull($this->iamOf(7));
    }

    public function test_shadow_cannot_join_admin_perm_group(): void
    {
        $iam = $this->shadowIam();
        $regular = (int) $this->iamOf(50)->id;
        $this->assertSame(409, $this->guard('PUT', '/api/v1/admin-perm/groups/3/members', ['iam_user_ids' => [$regular, $iam]])[0]);
        $this->assertSame(200, $this->guard('PUT', '/api/v1/admin-perm/groups/3/members', ['iam_user_ids' => [$regular]])[0]);
    }

    public function test_access_member_replace_keeps_shadow_by_scope(): void
    {
        $iam = $this->shadowIam();  // 范围只有系统 11
        $regular = (int) $this->iamOf(50)->id;
        // 客户在系统 11 整表保存时把影子成员漏掉了：自动补回
        [$st, $req] = $this->guard('PUT', '/api/v1/system-apps/11/access-members', ['iam_user_ids' => [$regular]]);
        $this->assertSame(200, $st);
        $this->assertSame([$regular, $iam], $req->input('iam_user_ids'));
        // 客户想把影子成员加到范围外的系统 12：剔掉
        [, $req] = $this->guard('PUT', '/api/v1/system-apps/12/access-members', ['iam_user_ids' => [$regular, $iam]]);
        $this->assertSame([$regular], $req->input('iam_user_ids'));
        // 没有影子成员涉及时请求原样不动
        [, $req] = $this->guard('PUT', '/api/v1/system-apps/12/access-members', ['iam_user_ids' => [$regular]]);
        $this->assertSame([$regular], $req->input('iam_user_ids'));
    }

    public function test_customer_cannot_grant_menus_to_shadow_member(): void
    {
        // XB2（RB2 P2-3）
        $iam = $this->shadowIam();
        $regular = (int) $this->iamOf(50)->id;
        [$st, , $body] = $this->guard('PUT', '/api/v1/member-menu-grants/'.$iam, ['route_keys' => ['forms']]);
        $this->assertSame(409, $st);
        $this->assertSame('DELEGATE_SHADOW_MEMBER', $body['code']);
        $this->assertSame(200, $this->guard('PUT', '/api/v1/member-menu-grants/'.$regular, ['route_keys' => ['forms']])[0]);
        $this->assertSame(200, $this->guard('GET', '/api/v1/member-menu-grants/'.$iam)[0]);
    }

    public function test_member_import_is_blocked_while_a_registered_shadow_row_is_soft_deleted(): void
    {
        // XB2（RB2 P2-3）：上游导入对已在册成员一律报「已是本企业成员」不改；能被改动的只有软删的行
        $iam = $this->shadowIam();
        $rows = ['rows' => [['mobile' => '13800000000', 'display_name' => 'x']]];
        $this->assertSame(200, $this->guard('POST', '/api/v1/org/members/import', $rows)[0], '影子成员在册：导入放行（上游会拒绝改它）');
        DB::connection(self::T)->table('iam_user')->where('id', $iam)->update(['deleted_at' => now()]);
        [$st, $seen, $body] = $this->guard('POST', '/api/v1/org/members/import', $rows);
        $this->assertSame(409, $st);
        $this->assertNull($seen, '没交给上游');
        $this->assertSame('DELEGATE_SHADOW_MEMBER', $body['code']);
        // 其他 POST 不受影响
        $this->assertSame(200, $this->guard('POST', '/api/v1/org/members', ['mobile' => '1'])[0]);
        // 委托结束后不再拦
        DB::table(DelegateMembers::TABLE)->update(['removed_at' => now()]);
        $this->assertSame(200, $this->guard('POST', '/api/v1/org/members/import', $rows)[0]);
    }
}
