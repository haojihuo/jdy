<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WechatOpenidTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_ID = 7;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.company.url' => 'http://company.test',
            'wechat.official_account.timeout' => 5,
            'wechat.official_account.oauth_scope' => 'snsapi_userinfo',
        ]);
    }

    public function test_missing_code_returns_422(): void
    {
        $response = $this->postJson('/api/v1/auth/wechat/openid', [
            'company_id' => self::COMPANY_ID,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_missing_company_id_returns_422(): void
    {
        $response = $this->postJson('/api/v1/auth/wechat/openid', [
            'code' => 'oauth-code-123',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['company_id']);
    }

    public function test_authorize_url_returns_wechat_oauth_link(): void
    {
        $this->fakeWeixinCredentials();

        $response = $this->postJson('/api/v1/auth/wechat/authorize-url', [
            'company_id' => self::COMPANY_ID,
            'redirect_uri' => 'https://app.example.com/m/?cid=7',
            'state' => 'csrf-token',
            'scope' => 'snsapi_base',
        ]);

        $response->assertOk()
            ->assertJsonPath('appid', 'wx_test_app_id')
            ->assertJsonPath('scope', 'snsapi_base')
            ->assertJsonPath('state', 'csrf-token')
            ->assertJsonPath('company_id', self::COMPANY_ID);

        $url = (string) $response->json('authorize_url');
        $this->assertStringStartsWith('https://open.weixin.qq.com/connect/oauth2/authorize?', $url);
        $this->assertStringEndsWith('#wechat_redirect', $url);
        $this->assertStringContainsString('appid=wx_test_app_id', $url);
        $this->assertStringContainsString('scope=snsapi_base', $url);
        $this->assertStringContainsString('state=csrf-token', $url);
        $this->assertStringContainsString(
            'redirect_uri='.rawurlencode('https://app.example.com/m/?cid=7'),
            $url,
        );

        Http::assertSent(function ($request) {
            return $request->url() === 'http://company.test/api/v1/internal/weixin-credentials'
                && $request->hasHeader('X-Company-Id', (string) self::COMPANY_ID);
        });
    }

    public function test_wechat_success_returns_openid(): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-bind/gate' => Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://app.example.com']), // jdy2-wxbind: gate fake
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response($this->credentialsPayload()),
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'access_token' => 'ACCESS_TOKEN',
                'expires_in' => 7200,
                'refresh_token' => 'REFRESH_TOKEN',
                'openid' => 'o-test-openid',
                'scope' => 'snsapi_base',
                'unionid' => 'u-test-unionid',
            ]),
        ]);

        $response = $this->postJson('/api/v1/auth/wechat/openid', [
            'company_id' => self::COMPANY_ID,
            'code' => 'oauth-code-123',
        ]);

        $response->assertOk()
            ->assertJsonPath('openid', 'o-test-openid')
            ->assertJsonPath('unionid', 'u-test-unionid')
            ->assertJsonMissing(['access_token', 'refresh_token']);

        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://api.weixin.qq.com/sns/oauth2/access_token')
                && $request['appid'] === 'wx_test_app_id'
                && $request['secret'] === 'wx_test_secret'
                && $request['code'] === 'oauth-code-123'
                && $request['grant_type'] === 'authorization_code';
        });
    }

    public function test_wechat_invalid_code_returns_400_with_errcode(): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-bind/gate' => Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://app.example.com']), // jdy2-wxbind: gate fake
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response($this->credentialsPayload()),
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'errcode' => 40029,
                'errmsg' => 'invalid code',
            ]),
        ]);

        $response = $this->postJson('/api/v1/auth/wechat/openid', [
            'company_id' => self::COMPANY_ID,
            'code' => 'bad-code',
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('message', "\u{5fae}\u{4fe1}\u{6388}\u{6743}\u{7801}\u{65e0}\u{6548}\u{6216}\u{5df2}\u{8fc7}\u{671f}\uff0c\u{8bf7}\u{91cd}\u{65b0}\u{6388}\u{6743}")
            ->assertJsonPath('wechat_errcode', 40029);
    }

    public function test_company_not_found_returns_404(): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-bind/gate' => Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://app.example.com']), // jdy2-wxbind: gate fake
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response(
                ['message' => 'Company not found'],
                404,
            ),
        ]);

        $response = $this->postJson('/api/v1/auth/wechat/openid', [
            'company_id' => self::COMPANY_ID,
            'code' => 'any-code',
        ]);

        $response->assertStatus(404)
            ->assertJsonPath('message', "\u{4f01}\u{4e1a} 7 \u{4e0d}\u{5b58}\u{5728}");
    }

    public function test_missing_wechat_config_returns_503(): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-bind/gate' => Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://app.example.com']), // jdy2-wxbind: gate fake
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response([
                'company_id' => self::COMPANY_ID,
                'appid' => null,
                'appsecret' => null,
                'token' => null,
            ]),
        ]);

        $response = $this->postJson('/api/v1/auth/wechat/openid', [
            'company_id' => self::COMPANY_ID,
            'code' => 'any-code',
        ]);

        $response->assertStatus(503)
            ->assertJsonPath('message', "\u{8be5}\u{4f01}\u{4e1a}\u{5c1a}\u{672a}\u{914d}\u{7f6e}\u{5fae}\u{4fe1}\u{516c}\u{4f17}\u{53f7}");
    }

    /**
     * @return array<string, mixed>
     */
    private function credentialsPayload(): array
    {
        return [
            'company_id' => self::COMPANY_ID,
            'appid' => 'wx_test_app_id',
            'appsecret' => 'wx_test_secret',
            'token' => 'wx_test_token',
        ];
    }

    private function fakeWeixinCredentials(): void
    {
        Http::fake([
            'http://company.test/api/v1/internal/weixin-bind/gate' => Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://app.example.com']), // jdy2-wxbind: gate fake
            'http://company.test/api/v1/internal/weixin-credentials' => Http::response($this->credentialsPayload()),
        ]);
    }
}
