<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthConcurrentSessionTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_ID = 15;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.company.url' => 'http://company.test',
            'sms.fixed_code' => '123456',
            'wechat.official_account.timeout' => 5,
        ]);

        Http::fake([
            'http://company.test/api/v1/internal/companies/'.self::COMPANY_ID.'/summary' => Http::response([
                'id' => self::COMPANY_ID,
                'name' => 'Concurrent Co',
                'status' => 'active',
            ]),
            'http://company.test/api/v1/org/*' => Http::response(['message' => 'missing'], 404),
        ]);
    }

    public function test_password_login_twice_keeps_both_tokens(): void
    {
        $user = $this->seedMember('13800138501');

        $first = $this->passwordLogin('13800138501');
        $second = $this->passwordLogin('13800138501');

        $this->assertNotSame($first, $second);
        $this->assertSame(2, $user->fresh()->tokens()->count());
        $this->assertMeOk($first, $user->id);
        $this->assertMeOk($second, $user->id);
    }

    public function test_password_login_then_oa_login_keeps_both_tokens(): void
    {
        $user = $this->seedMember('13800138502');
        $passwordToken = $this->passwordLogin('13800138502');

        $this->fakeOaLoginHttp((int) $user->id); // jdy2-xg: confirmed first
        \App\Support\Jdy2\OaLogin::confirm(self::COMPANY_ID, $user, 'o-concurrent-openid');

        $oa = $this->postJson('/api/v1/auth/wechat/oa-login', [
            'company_id' => self::COMPANY_ID,
            'code' => 'oa-oauth-code',
        ]);
        $oa->assertOk()
            ->assertJsonPath('bound', true)
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', self::COMPANY_ID);

        $oaToken = (string) $oa->json('token');
        $this->assertNotSame($passwordToken, $oaToken);
        $this->assertSame(2, $user->fresh()->tokens()->count());
        $this->assertMeOk($passwordToken, $user->id);
        $this->assertMeOk($oaToken, $user->id);
    }

    public function test_logout_revokes_only_current_token(): void
    {
        $user = $this->seedMember('13800138503');
        $first = $this->passwordLogin('13800138503');
        $second = $this->passwordLogin('13800138503');

        $this->postJson('/api/v1/auth/logout', [], [
            'Authorization' => 'Bearer '.$first,
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$first,
        ])->assertUnauthorized();

        $this->assertMeOk($second, $user->id);
        $this->assertSame(1, $user->fresh()->tokens()->count());
    }

    public function test_prelogin_session_does_not_revoke_company_token(): void
    {
        $user = $this->seedMember('13800138504');
        $companyToken = $this->passwordLogin('13800138504');

        $prelogin = $this->postJson('/api/v1/auth/prelogin-session', [
            'username' => '13800138504',
            'password' => 'secret123',
        ]);
        $prelogin->assertOk();

        $preloginToken = (string) $prelogin->json('token');
        $this->assertSame(2, $user->fresh()->tokens()->count());
        $this->assertMeOk($companyToken, $user->id, self::COMPANY_ID);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$preloginToken,
        ])->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', null);
    }

    public function test_change_password_revokes_other_tokens_and_keeps_current(): void
    {
        $user = $this->seedMember('13800138505');
        $other = $this->passwordLogin('13800138505');
        $current = $this->passwordLogin('13800138505');

        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138505',
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer '.$current,
        ])->assertOk();

        $this->postJson('/api/v1/auth/change-password', [
            'mobile' => '13800138505',
            'code' => '123456',
            'password' => 'newpass123',
        ], [
            'Authorization' => 'Bearer '.$current,
        ])->assertOk();

        $this->assertSame(1, $user->fresh()->tokens()->count());
        $this->assertMeOk($current, $user->id);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$other,
        ])->assertUnauthorized();
    }

    public function test_password_login_writes_client_to_token_name(): void
    {
        $user = $this->seedMember('13800138506');
        $this->passwordLogin('13800138506', 'h5');

        $this->assertSame('auth:h5', $user->fresh()->tokens()->latest('id')->first()?->name);
    }

    public function test_password_login_guesses_h5_from_user_agent(): void
    {
        $user = $this->seedMember('13800138507');
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15',
        ])->postJson('/api/v1/auth/login', [
            'username' => '13800138507',
            'password' => 'secret123',
            'company_id' => self::COMPANY_ID,
        ])->assertOk();

        $this->assertSame('auth:h5', $user->fresh()->tokens()->latest('id')->first()?->name);
    }

    public function test_oa_login_writes_wechat_oa_token_name_and_keeps_password_token(): void
    {
        $user = $this->seedMember('13800138508');
        $this->passwordLogin('13800138508', 'pc');
        $this->fakeOaLoginHttp((int) $user->id); // jdy2-xg: confirmed first
        \App\Support\Jdy2\OaLogin::confirm(self::COMPANY_ID, $user, 'o-concurrent-openid');

        $this->postJson('/api/v1/auth/wechat/oa-login', [
            'company_id' => self::COMPANY_ID,
            'code' => 'oa-oauth-code',
        ])->assertOk();

        $names = $user->fresh()->tokens()->pluck('name')->sort()->values()->all();
        $this->assertSame(['auth:pc', 'auth:wechat_oa'], $names);
    }

    public function test_prelogin_writes_prelogin_client_name(): void
    {
        $user = $this->seedMember('13800138509');
        $this->postJson('/api/v1/auth/prelogin-session', [
            'username' => '13800138509',
            'password' => 'secret123',
            'client' => 'h5',
        ])->assertOk();

        $this->assertSame('prelogin:h5', $user->fresh()->tokens()->latest('id')->first()?->name);
    }

    public function test_password_login_rejects_unknown_client(): void
    {
        $this->seedMember('13800138510');
        $this->postJson('/api/v1/auth/login', [
            'username' => '13800138510',
            'password' => 'secret123',
            'company_id' => self::COMPANY_ID,
            'client' => 'tablet',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['client']);
    }

    private function seedMember(string $mobile): User
    {
        $user = User::factory()->create([
            'mobile' => $mobile,
            'password' => 'secret123',
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => self::COMPANY_ID,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => true,
        ]);

        return $user;
    }

    private function passwordLogin(string $mobile, ?string $client = null): string
    {
        $body = [
            'username' => $mobile,
            'password' => 'secret123',
            'company_id' => self::COMPANY_ID,
        ];
        if ($client !== null) {
            $body['client'] = $client;
        }

        $login = $this->postJson('/api/v1/auth/login', $body);
        $login->assertOk()->assertJsonStructure(['token']);

        return (string) $login->json('token');
    }

    private function assertMeOk(string $token, int $userId, int $companyId = self::COMPANY_ID): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$token,
        ])->assertOk()
            ->assertJsonPath('user_id', $userId)
            ->assertJsonPath('company_id', $companyId);
    }

    private function fakeOaLoginHttp(int $userId): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-bind/gate' => Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://app.example.com']), // jdy2-wxbind: gate fake
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response([
                'company_id' => self::COMPANY_ID,
                'appid' => 'wx_test_app_id',
                'appsecret' => 'wx_test_secret',
                'token' => 'wx_test_token',
            ]),
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-concurrent-openid',
                'unionid' => 'u-concurrent-unionid',
            ]),
            'http://company.test/api/v1/internal/weixin-member-bind/find-by-openid*' => Http::response([
                'user_id' => $userId,
                'iam_user_id' => $userId,
                'openid' => 'o-concurrent-openid',
                'unionid' => 'u-concurrent-unionid',
                'member_name' => 'concurrent',
            ]),
            'http://company.test/api/v1/internal/companies/'.self::COMPANY_ID.'/summary' => Http::response([
                'id' => self::COMPANY_ID,
                'name' => 'Concurrent Co',
                'status' => 'active',
            ]),
            'http://company.test/api/v1/org/*' => Http::response(['message' => 'missing'], 404),
        ]);
    }
}
