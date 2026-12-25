<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\StaleGrants;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * jdy2 overlay（XC 管理员权限）：改别人账号的级别规则、系统成员的范围、内部写接口口令、旧授权收回。
 * 完整流程（含成功路径）在 product/fix-handoff/XC-管理员权限.md 的真 HTTP 链路里测。
 */
class Jdy2AdminRightsCompanyTest extends TestCase
{
    use RefreshDatabase;

    private const C = TenantConnectionManager::MYSQL_CONNECTION;

    private int $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2.peer_account_guard' => true, 'jdy2.admin_first_login_guard' => true]);
        config(['tenant.app_db_enabled' => false, 'services.internal.token' => 'itok', 'jdy2.internal_write_guard' => 'enforce', 'services.users.base_url' => 'http://users.test',
            'database.connections.'.self::C => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(self::C);
        $s = Schema::connection(self::C);
        $tables = [
            'iam_user' => ['user_id', 'display_name', 'permission_level', 'employment_status', 'employee_no', 'deleted_at'],
            'system_apps' => ['name', 'created_by_user_id'],
            'admin_perm_group' => ['domain', 'name', 'status'],
            'admin_perm_group_member' => ['group_id', 'iam_user_id'],
            'admin_perm_group_item' => ['group_id', 'perm_key', 'access_level'],
            'admin_perm_build_scope' => ['group_id', 'scope_mode', 'system_app_id', 'column_id'],
            'sys_app_access_member' => ['system_app_id', 'iam_user_id'],
            'form_publish_scope_member' => ['publish_id', 'scope_id', 'iam_user_id'],
            'member_menu_grant' => ['iam_user_id', 'route_key'],
        ];
        foreach ($tables as $name => $cols) {
            $s->create($name, function (Blueprint $t) use ($cols): void {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable();
                foreach ($cols as $c) {
                    str_ends_with($c, '_id') || $c === 'status' || $c === 'employment_status' ? $t->integer($c)->nullable() : $t->string($c)->nullable();
                }
                $t->timestamps();
            });
        }
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());
        $this->mock(TenantMysqlMigrationService::class, fn ($m) => $m->shouldReceive('ensureSchema')->andReturnNull());
        $this->company = (int) Company::query()->forceCreate(['name' => 'XC', 'code' => 'XC-'.uniqid(), 'provision_status' => 'ready', 'creator_user_id' => 1])->id;
        // 1 创建人，2 另一个超管，3 4 管理员，5 员工
        foreach ([1 => 'super_admin', 2 => 'super_admin', 3 => 'admin', 4 => 'admin', 5 => 'employee'] as $u => $level) {
            IamUser::query()->forceCreate(['id' => $u * 10, 'company_id' => $this->company, 'user_id' => $u, 'display_name' => 'u'.$u, 'permission_level' => $level, 'employment_status' => 1]);
        }
        Http::fake(['users.test/*' => Http::response(['items' => [], 'users' => []])]);
    }

    private function row(string $table, array $values): int
    {
        return (int) DB::connection(self::C)->table($table)->insertGetId($values + ['company_id' => $this->company]);
    }

    private function h(int $user): array
    {
        return ['X-Company-Id' => (string) $this->company, 'X-User-Id' => (string) $user, 'Accept' => 'application/json'];
    }

    /** @return array<string, array{0: int, 1: string, 2: int, 3: array<string, mixed>}> */
    public static function forbidden(): array
    {
        return [
            '管理员移除同级' => [3, 'DELETE', 40, []],
            '普通员工移除管理员' => [5, 'DELETE', 40, []],
            '管理员移除超管' => [3, 'DELETE', 20, []],
            '超管给超管降级' => [2, 'PATCH', 10, ['permission_level' => 'employee']],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_cannot_touch_same_or_higher_level(int $operator, string $method, int $target, array $body): void
    {
        $this->withHeaders($this->h($operator))->json($method, '/api/v1/org/members/'.$target, $body)->assertStatus(403);
        $this->withHeaders($this->h($operator))->json($method, '/api/v1/org/%6Dembers/'.$target, $body)->assertStatus(403);
        $this->assertSame(5, IamUser::query()->count());
    }

    public function test_mobile_change_is_not_let_through_when_current_value_is_unknown(): void
    {
        foreach ([['mobile' => '13900000999'], ['member_status' => 'frozen']] as $body) {
            $this->withHeaders($this->h(3))->patchJson('/api/v1/org/members/40', $body)->assertStatus(503);
        }
    }

    public function test_access_members_need_scope_and_maintain(): void
    {
        $g = $this->row('admin_perm_group', ['domain' => 'basic', 'name' => 'g', 'status' => 1]);
        $this->row('admin_perm_group_member', ['group_id' => $g, 'iam_user_id' => 30]);
        $this->row('admin_perm_group_item', ['group_id' => $g, 'perm_key' => 'systemConfig', 'access_level' => 'edit']);
        $this->row('admin_perm_build_scope', ['group_id' => $g, 'scope_mode' => 'custom', 'system_app_id' => 1]);
        $url = static fn (int $id): string => '/api/v1/system-apps/'.$id.'/access-members';
        $this->withHeaders($this->h(3))->putJson($url(1), ['iam_user_ids' => [30]])->assertStatus(403); // 有范围，没维护权
        $this->row('admin_perm_group_item', ['group_id' => $g, 'perm_key' => 'formDesignerMaintain', 'access_level' => 'edit']);
        $this->withHeaders($this->h(3))->putJson($url(2), ['iam_user_ids' => [30]])->assertStatus(403); // 范围外
        $this->assertNotSame(403, $this->withHeaders($this->h(3))->putJson($url(1), ['iam_user_ids' => [30]])->status());
        $this->assertNotSame(403, $this->withHeaders($this->h(2))->putJson($url(2), ['iam_user_ids' => [30]])->status());
    }

    private function grants(int $iam): void
    {
        $g = $this->row('admin_perm_group', ['domain' => 'basic', 'name' => '组甲', 'status' => 1]);
        $s = $this->row('system_apps', ['name' => '系统甲']);
        $this->row('admin_perm_group_member', ['group_id' => $g, 'iam_user_id' => $iam]);
        $this->row('sys_app_access_member', ['system_app_id' => $s, 'iam_user_id' => $iam]);
        $this->row('form_publish_scope_member', ['publish_id' => 7, 'iam_user_id' => $iam]);
        $this->row('member_menu_grant', ['iam_user_id' => $iam, 'route_key' => 'x']);
    }

    /** @return list<int> 权限组、系统成员、发布范围、菜单 */
    private function left(int $iam): array
    {
        return array_map(
            static fn (string $t): int => DB::connection(self::C)->table($t)->where('iam_user_id', $iam)->count(),
            ['admin_perm_group_member', 'sys_app_access_member', 'form_publish_scope_member', 'member_menu_grant'],
        );
    }

    public function test_removed_member_loses_all_grants_and_they_are_reported(): void
    {
        $this->grants(30);
        $this->grants(40);
        StaleGrants::take();
        IamUser::query()->find(30)->delete();
        $this->assertSame([0, 0, 0, 0], $this->left(30));
        $this->assertSame([1, 1, 1, 1], $this->left(40), '别人的不动');
        $log = StaleGrants::take();
        $this->assertSame(['组甲'], $log[0]['perm_groups']);
        $this->assertSame(['系统甲'], $log[0]['systems']);
        $this->assertSame([], StaleGrants::take());
    }

    public function test_rejoining_member_does_not_get_old_grants_back(): void
    {
        DB::connection(self::C)->table('iam_user')->where('id', 30)->update(['deleted_at' => now()]); // 修复上线之前移除的
        $this->grants(30);
        IamUser::withTrashed()->find(30)->restore();
        $this->assertSame([0, 0, 0, 0], $this->left(30));
    }

    public function test_level_change_clears_admin_rights_but_keeps_daily_access(): void
    {
        $this->grants(30);
        $iam = IamUser::query()->find(30);
        $iam->display_name = '改名';
        $iam->save();
        $this->assertSame([1, 1, 1, 1], $this->left(30), '改名不影响授权');
        $iam->permission_level = 'employee';
        $iam->save();
        $this->assertSame([0, 1, 1, 0], $this->left(30));
    }

    /** @return list<array{0: string, 1: string}> */
    public static function writes(): array
    {
        return [['POST', 'companies'], ['POST', 'companies/1/provision-db'], ['DELETE', 'internal/companies/1'], ['POST', 'internal/weixin-member-bind/bind'],
            ['PATCH', 'internal/org/avatar'], ['PATCH', 'internal/org/%61vatar'], ['POST', 'internal/jdy2/system-apps/1/claim-build-scope']];
    }

    #[DataProvider('writes')]
    public function test_internal_writes_need_token_even_when_switch_is_off(string $method, string $path): void
    {
        config(['jdy2.internal_token_enforce' => false]);
        $this->json($method, '/api/v1/'.$path, [])->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_REQUIRED');
        $r = $this->withHeaders(['X-Internal-Service-Token' => 'itok'])->json($method, '/api/v1/'.$path, []);
        $this->assertNotSame('INTERNAL_TOKEN_REQUIRED', $r->json('code'));
    }

    /** @return array<string, array{0: bool, 1: bool, 2: int, 3: string, 4: int, 5: array<string, mixed>, 6: bool}> 开关一、开关二、谁、做什么、对谁、内容、拦不拦 */
    public static function switches(): array
    {
        $m = ['mobile' => '13900000999'];
        $f = ['member_status' => 'frozen'];

        return [
            '都关：管理员改同级手机号，照旧' => [false, false, 3, 'PATCH', 40, $m, false],
            '都关：管理员冻结同级，照旧' => [false, false, 3, 'PATCH', 40, $f, false],
            '都关：管理员移除同级，照旧' => [false, false, 3, 'DELETE', 40, [], false],
            '都关：超管调整创建人以外的超管，照旧' => [false, false, 1, 'PATCH', 20, ['permission_level' => 'admin'], false],
            '都关：不能改超管手机号' => [false, false, 3, 'PATCH', 20, $m, true],
            '都关：不能冻结超管' => [false, false, 3, 'PATCH', 20, $f, true],
            '只开二：不能改没登录过的同级手机号' => [false, true, 3, 'PATCH', 40, $m, true],
            '只开二：冻结同级不受影响' => [false, true, 3, 'PATCH', 40, $f, false],
            '只开二：移除同级不受影响' => [false, true, 3, 'DELETE', 40, [], false],
            '只开二：超管可以改管理员手机号' => [false, true, 2, 'PATCH', 40, $m, false],
            '只开二：管理员可以改员工手机号' => [false, true, 3, 'PATCH', 50, $m, false],
            '只开二：改自己不受影响' => [false, true, 3, 'PATCH', 30, $m, false],
            '只开一：不能冻结同级' => [true, false, 3, 'PATCH', 40, $f, true],
            '只开一：不能移除同级' => [true, false, 3, 'DELETE', 40, [], true],
            '只开一：创建人可以管别的超管' => [true, false, 1, 'PATCH', 20, $f, false],
            '只开一：超管不能冻结别的超管' => [true, false, 2, 'PATCH', 10, $f, true],
            '只开一：管理员可以冻结员工' => [true, false, 3, 'PATCH', 50, $f, false],
        ];
    }

    /** 只看守卫自己拦没拦（checkers 直接调 check()），不受后面控制器的影响 */
    #[DataProvider('switches')]
    public function test_switches(bool $peer, bool $first, int $operator, string $method, int $target, array $body, bool $denied): void
    {
        config(['jdy2.peer_account_guard' => $peer, 'jdy2.admin_first_login_guard' => $first]);
        $this->mock(\App\Domain\Org\UsersServiceClient::class, fn ($m) => $m->shouldReceive('batchProfiles')->andReturnUsing(
            static fn (array $ids): array => array_fill_keys($ids, ['mobile' => '13800000000', 'member_status' => 'active'])));
        $request = \Illuminate\Http\Request::create('/api/v1/org/members/'.$target, $method, $body);
        $removed = 0;
        $result = (new \ReflectionMethod(\App\Http\Middleware\Jdy2OrgGuard::class, 'check'))
            ->invokeArgs(app(\App\Http\Middleware\Jdy2OrgGuard::class), [$request, $this->company, $operator, &$removed]);
        $this->assertSame($denied, $result !== null, (string) $result?->getContent());
    }
}
