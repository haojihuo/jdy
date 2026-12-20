<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WechatBindTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_ID = 9;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.company.url' => 'http://company.test',
            'wechat.official_account.timeout' => 5,
        ]);
    }

    public function test_bind_persists_wechat_identity_for_authenticated_user(): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response([
                'company_id' => self::COMPANY_ID,
                'appid' => 'wx_test_app_id',
                'appsecret' => 'wx_test_secret',
                'token' => 'wx_test_token',
            ]),
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-bind-openid',
                'unionid' => 'u-bind-unionid',
                'access_token' => 'ACCESS_TOKEN',
                'expires_in' => 7200,
            ]),
        ]);

        $user = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/wechat/bind', [
            'company_id' => self::COMPANY_ID,
            'channel' => 'oa',
            'code' => 'oauth-code-bind',
        ]);

        $response->assertOk()
            ->assertJsonPath('wechat_bound', true);

        $user->refresh();
        $this->assertSame('u-bind-unionid', $user->wechat_unionid);
        $this->assertSame('o-bind-openid', $user->wechat_openid);
        $this->assertNotNull($user->wechat_bound_at);
    }

    public function test_bind_rejects_duplicate_unionid(): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response([
                'company_id' => self::COMPANY_ID,
                'appid' => 'wx_test_app_id',
                'appsecret' => 'wx_test_secret',
                'token' => null,
            ]),
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-other-openid',
                'unionid' => 'u-taken-unionid',
            ]),
        ]);

        User::factory()->create([
            'wechat_unionid' => 'u-taken-unionid',
            'wechat_openid' => 'o-existing-openid',
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/wechat/bind', [
            'company_id' => self::COMPANY_ID,
            'channel' => 'oa',
            'code' => 'oauth-code-dup',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_bind_defaults_to_open_platform_without_company_id(): void
    {
        config([
            'wechat.open_platform.app_id' => 'wx_open_app_id',
            'wechat.open_platform.secret' => 'wx_open_secret',
            'wechat.open_platform.timeout' => 5,
        ]);

        Http::fake([
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-default-openid',
                'unionid' => 'u-default-unionid',
            ]),
        ]);

        $user = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/wechat/bind', [
            'code' => 'qrconnect-default',
        ]);

        $response->assertOk()
            ->assertJsonPath('wechat_bound', true);

        $user->refresh();
        $this->assertSame('o-default-openid', $user->wechat_openid);
    }

    public function test_bind_with_open_platform_channel(): void
    {
        config([
            'wechat.open_platform.app_id' => 'wx_open_app_id',
            'wechat.open_platform.secret' => 'wx_open_secret',
            'wechat.open_platform.timeout' => 5,
        ]);

        Http::fake([
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-open-platform-openid',
                'unionid' => 'u-open-platform-unionid',
            ]),
        ]);

        $user = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/wechat/bind', [
            'code' => 'qrconnect-code',
            'channel' => 'open_platform',
        ]);

        $response->assertOk()
            ->assertJsonPath('wechat_bound', true);

        $user->refresh();
        $this->assertSame('u-open-platform-unionid', $user->wechat_unionid);
        $this->assertSame('o-open-platform-openid', $user->wechat_openid);
    }

    public function test_unbind_clears_wechat_identity(): void
    {
        $user = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
            'wechat_unionid' => 'u-unbind-unionid',
            'wechat_openid' => 'o-unbind-openid',
            'wechat_bound_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/wechat/unbind');

        $response->assertOk()
            ->assertJsonPath('wechat_bound', false)
            ->assertJsonPath('wechat_bound_at', null);

        $user->refresh();
        $this->assertNull($user->wechat_unionid);
        $this->assertNull($user->wechat_openid);
        $this->assertNull($user->wechat_bound_at);
    }

    public function test_unbind_rejects_when_not_bound(): void
    {
        $user = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/wechat/unbind');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['wechat']);
    }

    public function test_me_includes_wechat_bound_flag(): void
    {
        $user = User::factory()->create([
            'wechat_unionid' => 'u-me-unionid',
            'wechat_openid' => 'o-me-openid',
            'wechat_bound_at' => now(),
        ]);

        $token = $user->createToken('auth', ['*']);
        $token->accessToken->company_id = 4;
        $token->accessToken->save();

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/me');

        $response->assertOk()
            ->assertJsonPath('wechat_bound', true);
    }
}
