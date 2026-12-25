<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2InternalWriteGuard;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** jdy2 overlay（XC 管理员权限）：内部写接口必须带口令、代绑微信的级别、弱密码开关、老短信入口 */
class Jdy2AdminRightsUsersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2.peer_account_guard' => true, 'jdy2.admin_first_login_guard' => true]);
        config(['services.internal.token' => 'itok', 'jdy2.internal_token_enforce' => false, 'jdy2.internal_write_guard' => 'enforce', 'services.company.url' => 'http://company.test']);
    }

    /** @return list<array{0: string, 1: string}> */
    public static function writes(): array
    {
        return [
            ['POST', 'users/provision-by-mobile'], ['POST', 'users/provision-by-mobiles'], ['PATCH', 'users/5/mobile'], ['PUT', 'users/5'], ['POST', 'users'], ['DELETE', 'users/5'],
            ['POST', 'user-companies/ensure'], ['POST', 'user-companies/ensure-batch'],
            ['PATCH', 'user-companies/member-status'], ['PATCH', 'user-companies/permission-level'],
            ['PATCH', 'user%2Dcompanies/permission-level'],
            ['POST', 'internal/jdy2/membership-removed'], ['DELETE', 'internal/company-sessions/3'],
        ];
    }

    #[DataProvider('writes')]
    public function test_internal_writes_need_token_even_when_switch_is_off(string $method, string $path): void
    {
        $this->json($method, '/api/v1/'.$path, [])->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_REQUIRED');
        $this->withHeaders(['X-Internal-Service-Token' => 'wrong'])->json($method, '/api/v1/'.$path, [])->assertStatus(403);
        $r = $this->withHeaders(['X-Internal-Service-Token' => 'itok'])->json($method, '/api/v1/'.$path, []);
        $this->assertNotSame('INTERNAL_TOKEN_REQUIRED', $r->json('code'));
        config(['services.internal.token' => '']);
        $this->withHeaders(['X-Internal-Service-Token' => ''])->json($method, '/api/v1/'.$path, [])->assertStatus(403);
    }

    public function test_internal_write_rules_cover_every_matching_route(): void
    {
        // 上游以后新增这几类写接口时，这条会提醒补进名单
        $guard = new Jdy2InternalWriteGuard();
        foreach (app('router')->getRoutes() as $route) {
            $methods = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']);
            if ($methods === [] || preg_match('#^api/v1/(users/(provision|\{)|user-companies/|internal/(jdy2/m|company-sessions))#', $route->uri()) !== 1) {
                continue;
            }
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $res = $guard->handle(Request::create($uri, (string) reset($methods)), static fn () => response('through'));
            $this->assertSame(403, $res->getStatusCode(), reset($methods).' '.$uri);
        }
    }

    public function test_reads_are_not_touched(): void
    {
        $this->assertNotSame(403, $this->getJson('/api/v1/users/lookup?mobile=13800138000&company_id=3')->status());
    }

    private function bindTicket(string $operatorLevel, string $targetLevel, bool $creator): int
    {
        $op = User::factory()->create(['status' => 1]);
        $target = User::factory()->create(['status' => 1, 'mobile' => '13893257615', 'email' => 'x'.uniqid().'@provision.newcube.local', 'must_change_password' => true, 'last_login_at' => null]);
        foreach ([$op, $target] as $u) {
            UserCompany::query()->create(['user_id' => $u->id, 'company_id' => 12, 'member_status' => 'active', 'is_owner' => false]);
        }
        config(['wechat.open_platform.app_id' => 'a', 'wechat.open_platform.secret' => 'b']);
        Http::fake(function ($r) use ($op, $target, $operatorLevel, $targetLevel, $creator) {
            if (str_contains($r->url(), '/profile')) {
                $isOp = str_contains($r->url(), '/platform-users/'.$op->id.'/');

                return Http::response(['user_id' => $isOp ? $op->id : $target->id, 'display_name' => 'n', 'permission_level' => $isOp ? $operatorLevel : $targetLevel]);
            }

            return Http::response(['id' => 12, 'name' => 'c', 'creator_user_id' => $creator ? $op->id : 999999]);
        });
        $token = $op->createToken('auth', ['*']);
        $token->accessToken->company_id = 12;
        $token->accessToken->save();

        return $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/wechat/member-bind-ticket', ['target_user_id' => $target->id, 'channel' => 'open_platform'])->status();
    }

    public function test_wechat_delegate_bind_needs_higher_level(): void
    {
        $this->assertSame(403, $this->bindTicket('admin', 'super_admin', false));
    }

    public function test_wechat_delegate_bind_same_level_denied(): void
    {
        $this->assertSame(403, $this->bindTicket('super_admin', 'super_admin', false));
    }

    public function test_wechat_delegate_bind_unknown_level_denied(): void
    {
        $this->assertSame(403, $this->bindTicket('super_admin', '', false));
    }

    public function test_wechat_delegate_bind_lower_level_and_creator_allowed(): void
    {
        $this->assertSame(200, $this->bindTicket('admin', 'employee', false));
    }

    public function test_wechat_delegate_bind_creator_may_bind_other_super(): void
    {
        $this->assertSame(200, $this->bindTicket('super_admin', 'super_admin', true));
    }

    public function test_legacy_sms_entries_are_closed_but_change_password_code_is_not(): void
    {
        config(['jdy2.legacy_sms_flows' => false]);
        $this->postJson('/api/v1/auth/register', [])->assertStatus(410)->assertJsonPath('code', 'PUBLIC_SMS_FLOW_CLOSED');
        $this->postJson('/api/v1/auth/reset-password', [])->assertStatus(410);
        foreach (['register', 'reset_password', " register\0", ['register']] as $scene) {
            $this->postJson('/api/v1/auth/sms/send', ['mobile' => '13800138001', 'scene' => $scene])->assertStatus(410);
        }
        $this->postJson('/api/v1/auth/sms/send', ['mobile' => '13800138001', 'scene' => 'change_password'])->assertStatus(401);
    }
}
