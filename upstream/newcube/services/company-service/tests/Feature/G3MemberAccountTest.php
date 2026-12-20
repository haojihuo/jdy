<?php

namespace Tests\Feature;

use App\Domain\Menus\AdminPermService;
use App\Domain\Menus\MemberMenuGrantService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（G3 2026-12-19，从 FD8 F2 的 Jdy2F2OrgTest 摘出账号两条，其余 F2 内容没上开发服）：
 *  - 管理员把成员密码重置为初始密码（谁能重置谁）；本人修改姓名。
 */
class G3MemberAccountTest extends TestCase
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
        $reply = Http::response(['initial_password' => '123456', 'must_change_password' => true, 'tokens_revoked' => 1]);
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

        $this->postJson($url(4), [], $this->h(3))->assertOk()->assertJsonPath('initial_password', '123456')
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
