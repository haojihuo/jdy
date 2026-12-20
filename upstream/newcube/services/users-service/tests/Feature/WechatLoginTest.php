<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WechatLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'wechat.open_platform.app_id' => 'wx_open_app_id',
            'wechat.open_platform.secret' => 'wx_open_secret',
            'wechat.open_platform.timeout' => 5,
            'services.company.url' => '',
        ]);
    }

    public function test_wechat_companies_returns_ticket_for_bound_user(): void
    {
        Http::fake([
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-login-openid',
                'unionid' => 'u-login-unionid',
            ]),
        ]);

        $user = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
            'wechat_unionid' => 'u-login-unionid',
            'wechat_openid' => 'o-login-openid',
        ]);

        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 9,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => true,
        ]);

        $response = $this->postJson('/api/v1/auth/wechat/companies', [
            'code' => 'qrconnect-login-code',
            'channel' => 'open_platform',
        ]);

        $response->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonStructure([
                'companies',
                'wechat_login_ticket',
                'expires_in',
            ]);
    }

    public function test_wechat_companies_rejects_unbound_identity(): void
    {
        Http::fake([
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-unbound-openid',
                'unionid' => 'u-unbound-unionid',
            ]),
        ]);

        $response = $this->postJson('/api/v1/auth/wechat/companies', [
            'code' => 'qrconnect-unbound',
            'channel' => 'open_platform',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_wechat_login_issues_token_with_ticket(): void
    {
        Http::fake([
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-login-openid-2',
                'unionid' => 'u-login-unionid-2',
            ]),
        ]);

        $user = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
            'wechat_unionid' => 'u-login-unionid-2',
            'wechat_openid' => 'o-login-openid-2',
        ]);

        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 12,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
        ]);

        $companiesResponse = $this->postJson('/api/v1/auth/wechat/companies', [
            'code' => 'qrconnect-login-code-2',
            'channel' => 'open_platform',
        ]);

        $ticket = (string) $companiesResponse->json('wechat_login_ticket');

        $loginResponse = $this->postJson('/api/v1/auth/wechat/login', [
            'wechat_login_ticket' => $ticket,
            'company_id' => 12,
        ]);

        $loginResponse->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', 12)
            ->assertJsonStructure(['token', 'token_type']);

        $this->assertSame('auth:pc', $user->fresh()->tokens()->latest('id')->first()?->name);
    }
}
