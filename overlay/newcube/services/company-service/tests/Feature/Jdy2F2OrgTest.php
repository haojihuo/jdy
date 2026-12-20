<?php

namespace Tests\Feature;

use App\Domain\Menus\AdminPermService;
use App\Domain\Menus\MemberMenuGrantService;
use App\Domain\Org\CompanyRoleQuotaService;
use App\Domain\Org\OrgMemberQuotaExceededException;
use App\Jdy2Billing\BillingDenied;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\Jdy2\MemberCreateGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（FD8 修复 F2）：
 *  - 行业字典迁移（空库也有数据，企业认证页不再 500）；
 *  - 新增成员的名额预检与「幽灵成员」补偿（MemberCreateGuard）；
 *  - 管理员重置成员密码（谁能重置谁）；本人修改姓名。
 */
class Jdy2F2OrgTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 100;

    private const T = 'tenant_mysql';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'itok', 'jdy2.internal_token_enforce' => false, 'services.users.base_url' => 'http://users.test']);

        config(['database.connections.'.self::T => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge(self::T);
        Schema::connection(self::T)->create('iam_user', function ($t) {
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
        $tm = Mockery::mock(TenantConnectionManager::class);
        $tm->shouldReceive('configureMysql')->andReturnNull();
        $this->app->instance(TenantConnectionManager::class, $tm);
    }

    // ---- P0 行业字典 ----

    public function test_industry_dictionary_seeded_and_cascader_works(): void
    {
        $this->assertTrue(Schema::hasTable('industry'));
        $this->assertSame(20, DB::table('industry')->where('subid', '00')->count(), '20 个门类');
        $this->assertSame(97, DB::table('industry')->where('subid', '<>', '00')->distinct()->count('subid'), '97 个大类');
        $total = DB::table('industry')->count();

        $r = $this->getJson('/api/v1/industries/cascader/options')->assertOk();
        $items = $r->json('items');
        $this->assertCount(20, $items);
        $this->assertSame('农、林、牧、渔业', $items[0]['label']);
        $this->assertSame('农业', $items[0]['children'][0]['label']);
        $this->assertSame('农、林、牧、渔业 / 农业 / 农业', $items[0]['children'][0]['children'][0]['value']);
        $this->getJson('/api/v1/industries/search?keyword='.urlencode('互联网和相关'))->assertOk()->assertJsonPath('items.0.full_path', '信息传输、软件和信息技术服务业 / 互联网和相关服务 / 互联网和相关服务');

        // 迁移重跑不重复插入
        $m = require database_path('migrations/2026_12_10_800001_create_jdy2_industry_dictionary.php');
        $m->up();
        $this->assertSame($total, DB::table('industry')->count());
        $labels = array_column($items, 'label');
        foreach (['房地产业', '教育', '国际组织'] as $section) {
            $this->assertContains($section, $labels, '只有一个同名大类的门类也在级联里');
        }
        $edu = $items[array_search('教育', $labels, true)];
        $this->assertSame('教育', $edu['children'][0]['label']);
        $this->assertContains('高等教育', array_column($edu['children'][0]['children'], 'label'));
    }

    // ---- P1 新增成员：名额预检 / 幽灵成员 ----

    private function memberRequest(string $level = 'employee'): Request
    {
        return Request::create('/api/v1/org/members', 'POST', ['mobile' => '13900000001', 'display_name' => '新人', 'permission_level' => $level]);
    }

    public function test_precheck_quota_returns_same_errors_before_any_write(): void
    {
        $q = Mockery::mock(CompanyRoleQuotaService::class);
        $q->shouldReceive('assertCanOccupyRole')->with(self::COMPANY, 'employee')->once()
            ->andThrow(new BillingDenied(402, ['code' => 'QUOTA_EXCEEDED', 'message' => '席位已用完']));
        $q->shouldReceive('assertCanOccupyRole')->with(self::COMPANY, 'admin')->once()
            ->andThrow(new OrgMemberQuotaExceededException('admin', 3, 3, '管理员已达上限'));
        $q->shouldReceive('assertCanOccupyRole')->with(self::COMPANY, 'super_admin')->once()->andReturnNull();
        $this->app->instance(CompanyRoleQuotaService::class, $q);

        $r = MemberCreateGuard::precheckQuota($this->memberRequest('employee'), self::COMPANY);
        $this->assertSame(402, $r?->getStatusCode());
        $this->assertSame('QUOTA_EXCEEDED', $r?->getData(true)['code']);
        $r = MemberCreateGuard::precheckQuota($this->memberRequest('admin'), self::COMPANY);
        $this->assertSame(409, $r?->getStatusCode());
        $this->assertSame('PLAN_ROLE_QUOTA_EXCEEDED', $r?->getData(true)['code']);
        $this->assertNull(MemberCreateGuard::precheckQuota($this->memberRequest('super_admin'), self::COMPANY));
        $this->assertNull(MemberCreateGuard::precheckQuota($this->memberRequest('bogus'), self::COMPANY), '非法级别交给上游校验');
    }

    public function test_ghost_membership_is_removed_after_failed_create(): void
    {
        $state = ['member' => null];
        Http::fake([
            'users.test/api/v1/users/lookup*' => function () use (&$state) {
                return Http::response(['id' => 77, 'member_status' => $state['member']]);
            },
            'users.test/api/v1/internal/jdy2/membership-removed' => Http::response(['ok' => true]),
        ]);
        $req = $this->memberRequest();
        $before = MemberCreateGuard::snapshot($req, self::COMPANY);
        $this->assertSame(['user_id' => 77, 'member' => false], $before);

        // 请求失败但没留下成员关系：不动
        MemberCreateGuard::rollbackGhost($req, self::COMPANY, $before);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'membership-removed'));

        // 留下了 active 成员关系、租户库没有他 → 撤掉
        $state['member'] = 'active';
        MemberCreateGuard::rollbackGhost($req, self::COMPANY, $before);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'membership-removed') && $r['user_id'] === 77 && $r['company_id'] === self::COMPANY);

        // 原来就是成员：不动；租户库里已有他（并发新增成功）：不动
        $removed = fn () => Http::recorded(fn ($r) => str_contains($r->url(), 'membership-removed'))->count();
        $this->assertSame(1, $removed());
        MemberCreateGuard::rollbackGhost($req, self::COMPANY, ['user_id' => 77, 'member' => true]);
        DB::connection(self::T)->table('iam_user')->insert(['company_id' => self::COMPANY, 'user_id' => 77, 'permission_level' => 'employee']);
        MemberCreateGuard::rollbackGhost($req, self::COMPANY, $before);
        $this->assertSame(1, $removed());
    }

    // ---- P1 重置密码 / P2 修改姓名 ----

    private function seedOrg(): array
    {
        config(['jdy2.org_guard' => false]);
        DB::table('companies')->insert(['id' => self::COMPANY, 'name' => '测试企业', 'code' => 'c100', 'status' => 'active', 'provision_status' => 'ready', 'creator_user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        foreach ([1 => 'super_admin', 2 => 'super_admin', 3 => 'admin', 4 => 'employee', 5 => 'admin'] as $uid => $level) {
            $ids[$uid] = DB::connection(self::T)->table('iam_user')->insertGetId(['company_id' => self::COMPANY, 'user_id' => $uid, 'display_name' => '人'.$uid, 'permission_level' => $level]);
        }
        $perm = Mockery::mock(AdminPermService::class);
        $perm->shouldReceive('getPermissionLevel')->andReturnUsing(fn ($c, $u) => [1 => 'super_admin', 2 => 'super_admin', 3 => 'admin', 4 => 'employee', 5 => 'admin'][$u] ?? null);
        $this->app->instance(AdminPermService::class, $perm);
        $grants = Mockery::mock(MemberMenuGrantService::class);
        $grants->shouldReceive('canManageGrants')->andReturnUsing(fn ($c, $u) => in_array($u, [1, 2, 3], true));
        $this->app->instance(MemberMenuGrantService::class, $grants);

        return $ids;
    }

    private function h(int $uid): array
    {
        return ['X-Company-Id' => (string) self::COMPANY, 'X-User-Id' => (string) $uid];
    }

    public function test_reset_password_rules(): void
    {
        $ids = $this->seedOrg();
        $reply = Http::response(['temp_password' => 'Tmp9k3m7xq', 'must_change_password' => true, 'tokens_revoked' => 1]);
        Http::fake(['users.test/api/v1/internal/jdy2/member-password-reset' => function () use (&$reply) {
            return $reply;
        }]);
        $url = fn (int $uid) => '/api/v1/org/members/'.$ids[$uid].'/reset-password';

        $this->postJson($url(4), [])->assertStatus(401);
        $this->postJson($url(4), [], $this->h(4))->assertStatus(403)->assertJsonPath('code', 'ORG_PERMISSION_DENIED'); // 员工无权
        $this->postJson($url(2), [], $this->h(2))->assertStatus(409)->assertJsonPath('code', 'SELF_FORBIDDEN');
        $this->postJson($url(1), [], $this->h(2))->assertStatus(403); // 创建人
        $this->postJson($url(2), [], $this->h(1))->assertStatus(403); // 超管 → 超管
        $this->postJson($url(5), [], $this->h(3))->assertStatus(403); // 管理员 → 管理员
        $this->postJson('/api/v1/org/members/99999/reset-password', [], $this->h(1))->assertStatus(404);
        Http::assertNothingSent();

        $this->postJson($url(4), [], $this->h(3))->assertOk()->assertJsonPath('temp_password', 'Tmp9k3m7xq')
            ->assertJsonPath('must_change_password', true)->assertJsonPath('display_name', '人4');
        $this->postJson($url(3), [], $this->h(2))->assertOk();
        Http::assertSent(fn ($r) => $r['user_id'] === 4 && $r['operator_user_id'] === 3 && $r['company_id'] === self::COMPANY);

        // users-service 拒绝（账号还属于别的企业）：原样转达
        $reply = Http::response(['code' => 'MEMBER_HAS_OTHER_COMPANIES', 'message' => '该成员的平台账号还加入了其他企业'], 409);
        $this->postJson($url(4), [], $this->h(1))->assertStatus(409)->assertJsonPath('code', 'MEMBER_HAS_OTHER_COMPANIES');
        $reply = Http::response('boom', 500);
        $this->postJson($url(4), [], $this->h(1))->assertStatus(503);
    }

    public function test_update_own_display_name(): void
    {
        $ids = $this->seedOrg();
        Http::fake(['users.test/*' => Http::response(['ok' => true])]);
        $this->patchJson('/api/v1/org/me/display-name', ['display_name' => '  王五  '], $this->h(1))->assertOk()->assertJsonPath('display_name', '王五');
        $this->assertSame('王五', DB::connection(self::T)->table('iam_user')->where('id', $ids[1])->value('display_name'));
        $this->assertSame('人2', DB::connection(self::T)->table('iam_user')->where('id', $ids[2])->value('display_name'), '只改本人');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'me-cache/forget'));

        foreach (['', '   ', str_repeat('长', 33), '<script>', "a\x01b"] as $bad) {
            $this->patchJson('/api/v1/org/me/display-name', ['display_name' => $bad], $this->h(1))->assertStatus(422);
        }
        $this->patchJson('/api/v1/org/me/display-name', ['display_name' => '张三'], $this->h(99))->assertStatus(404);
    }
}
