<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinMemberBindService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\WeixinMemberBind;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * XG（S02-1）：成员绑定公众号的几道检查（company-service 一侧）。users-service 和微信是假的。
 * 不引用新增的类：拿到没打补丁的代码上跑，应当失败。
 */
class Jdy2MemberBindGuardTest extends TestCase
{
    use RefreshDatabase;

    private const CREATOR = 1, ADMIN = 2, STAFF = 3, ADMIN2 = 4;

    private const SITE = 'https://site.test';

    private Company $company;

    /** @var list<array<string, mixed>> */
    private array $revoked = [];

    private bool $usersDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $c = TenantConnectionManager::MYSQL_CONNECTION;
        config(['database.connections.'.$c => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'services.users.base_url' => 'http://users.test', 'services.internal.token' => 'xg-token', 'weixin.domain_verify_base_url' => self::SITE]);
        Cache::flush();
        DB::purge($c);
        Schema::connection($c)->create('iam_user', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('display_name', 64);
            $t->string('permission_level', 32)->default('employee');
            $t->unsignedTinyInteger('employment_status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::connection($c)->create('weixin_member_bind', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->unsignedBigInteger('iam_user_id')->nullable();
            $t->string('openid', 128)->unique();
            foreach (['unionid', 'nickname', 'avatar_url', 'member_name'] as $col) {
                $t->string($col, 512)->nullable();
            }
            $t->string('bind_source', 16)->default('self');
            $t->unsignedBigInteger('bound_by_user_id')->nullable();
            $t->dateTime('bound_at')->nullable();
            $t->timestamps();
        });
        $this->company = Company::query()->create(['name' => 'X', 'code' => 'XG', 'status' => 'active', 'wechat_appid' => 'wx0123456789abcdef', 'wechat_appsecret' => str_repeat('a', 32)]);
        $this->company->forceFill(['creator_user_id' => self::CREATOR])->save();
        foreach ([self::CREATOR => 'super_admin', self::ADMIN => 'admin', self::STAFF => 'employee', self::ADMIN2 => 'admin'] as $id => $level) {
            IamUser::query()->forceCreate(['company_id' => $this->company->id, 'user_id' => $id, 'display_name' => 'U'.$id, 'permission_level' => $level, 'employment_status' => 1]);
        }
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), '/oa-login/revoke')) {
                $this->revoked[] = $r->data();

                return $this->usersDown ? Http::response('', 500) : Http::response(['ok' => true]);
            }
            if (str_contains($r->url(), '/sns/oauth2/access_token')) {
                return Http::response(['access_token' => 'AT', 'openid' => 'O-'.($r->data()['code'] ?? ''), 'scope' => 'snsapi_base']);
            }

            return Http::response(['errcode' => 0, 'access_token' => 'T', 'expires_in' => 7200]);
        });
    }

    private function svc(): WeixinMemberBindService
    {
        return app(WeixinMemberBindService::class);
    }

    private function scan(int $operator, int $target, string $wechat): array
    {
        return $this->svc()->confirmByState($this->svc()->createTicket((int) $this->company->id, $operator, self::SITE.'/cb', $target)['state'], $wechat);
    }

    private function refused(callable $fn, string $field): void
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());

            return;
        }
        $this->fail('应当拒绝：'.$field);
    }

    private function openidOf(int $user): ?string
    {
        return WeixinMemberBind::query()->where('user_id', $user)->value('openid');
    }

    /** 代绑仍能用来收通知 */
    public function test_admin_bind_still_works_for_notifications(): void
    {
        $this->assertSame('admin', $this->scan(self::ADMIN, self::STAFF, 'staff')['bind_source']);
        $this->assertSame([self::STAFF => 'O-staff'], $this->svc()->mapOpenidsByUserIds([self::STAFF]));
    }

    public function test_admin_cannot_replace_a_bind_the_member_made(): void
    {
        $id = (int) $this->company->id;
        $this->svc()->bindUserByOpenid($id, self::STAFF, 'O-mine', null);
        $this->refused(fn () => $this->svc()->createTicket($id, self::ADMIN, self::SITE.'/cb', self::STAFF), 'target_user_id');
        // 先出票、成员后绑的，确认时也要拦
        WeixinMemberBind::query()->delete();
        $state = $this->svc()->createTicket($id, self::ADMIN, self::SITE.'/cb', self::STAFF)['state'];
        $this->svc()->bindUserByOpenid($id, self::STAFF, 'O-mine', null);
        $this->refused(fn () => $this->svc()->confirmByState($state, 'admin'), 'target_user_id');
        $this->assertSame('O-mine', $this->openidOf(self::STAFF));
    }

    /** 解绑、换绑先作废旧的自动登录；作废不了就不动 */
    public function test_old_login_is_revoked_before_the_bind_changes(): void
    {
        $id = (int) $this->company->id;
        $this->svc()->bindUserByOpenid($id, self::STAFF, 'O-mine', null);
        $this->assertSame([], $this->revoked);
        $this->usersDown = true;
        $this->refused(fn () => $this->svc()->unbindUser($id, self::STAFF), 'target_user_id');
        $this->refused(fn () => $this->scan(self::STAFF, self::STAFF, 'other'), 'target_user_id');
        $this->assertSame('O-mine', $this->openidOf(self::STAFF));

        $this->usersDown = false;
        $this->revoked = [];
        $this->scan(self::STAFF, self::STAFF, 'other');
        $this->svc()->unbindUser($id, self::STAFF);
        $this->assertNull($this->openidOf(self::STAFF));
        $this->assertSame([['company_id' => $id, 'user_id' => self::STAFF, 'forget' => true], ['company_id' => $id, 'user_id' => self::STAFF, 'forget' => true]], $this->revoked);
    }

    public function test_admin_can_only_unbind_members_below(): void
    {
        $id = (int) $this->company->id;
        foreach ([self::CREATOR, self::ADMIN2, self::STAFF] as $u) {
            $this->svc()->bindUserByOpenid($id, $u, 'O-'.$u, null);
        }
        $this->refused(fn () => $this->svc()->unbindUser($id, self::ADMIN, self::CREATOR), 'target_user_id');
        $this->refused(fn () => $this->svc()->unbindUser($id, self::ADMIN, self::ADMIN2), 'target_user_id');
        $this->svc()->unbindUser($id, self::ADMIN, self::STAFF);
        $this->svc()->unbindUser($id, self::CREATOR, self::ADMIN2);
        $this->assertSame([self::CREATOR], WeixinMemberBind::query()->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_result_only_comes_back_to_this_site(): void
    {
        foreach (['https://evil.test/cb', 'http://site.test/cb', 'https://site.test.evil.test/', 'https://site.test:8443/cb', 'https://x@site.test/cb', 'https://site.test\\@evil.test/'] as $uri) {
            $this->refused(fn () => $this->svc()->createTicket((int) $this->company->id, self::STAFF, $uri), 'redirect_uri');
        }
        $this->assertNotEmpty($this->svc()->createTicket((int) $this->company->id, self::STAFF, self::SITE.'/user-center/cb?x=1')['state']);
    }

    /** Cache::pull 是先读后删：另一个请求已经用过这张票据时，哪怕缓存里还看得到也不能再用 */
    public function test_a_ticket_is_used_once(): void
    {
        $state = $this->svc()->createTicket((int) $this->company->id, self::STAFF, self::SITE.'/cb')['state'];
        $key = 'weixin:member_bind:ticket:'.$state;
        $ticket = Cache::get($key);
        $this->svc()->confirmByState($state, 'one');
        Cache::put($key, $ticket, 60);
        $this->refused(fn () => $this->svc()->confirmByState($state, 'two'), 'state');
        $this->assertSame('O-one', $this->openidOf(self::STAFF));
    }

    /** 管理员拿自己的微信代绑过别人：他本人后来输密码绑自己，占着的那条让位；别人确认过的不让 */
    public function test_password_confirmed_owner_takes_the_wechat_back(): void
    {
        $id = (int) $this->company->id;
        $this->scan(self::ADMIN, self::STAFF, 'admin');
        $this->svc()->bindUserByOpenid($id, self::ADMIN, 'O-admin', null);
        $this->assertSame('O-admin', $this->openidOf(self::ADMIN));
        $this->assertNull($this->openidOf(self::STAFF));
        $this->refused(fn () => $this->svc()->bindUserByOpenid($id, self::STAFF, 'O-admin', null), 'openid');
    }
}
