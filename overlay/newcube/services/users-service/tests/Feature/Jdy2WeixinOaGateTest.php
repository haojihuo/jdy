<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 契约 product/31 第 7 节必修漏洞 3、4（users-service 一侧）。company-service 和微信都是假的。
 * 不引用任何新增的类：拿到没打补丁的代码上跑，「拒绝」的那几条应当失败。
 */
class Jdy2WeixinOaGateTest extends TestCase
{
    use RefreshDatabase;

    private const CID = 7;

    private const MOBILE = '13800138601';

    private bool $enabled = true;

    private bool $ticketOk = false;

    private bool $companyDown = false;

    private int $codeExchanges = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.company.url' => 'http://company.test', 'jdy2.login_max_failures' => 4]);
        Http::fake(function (Request $r) {
            $u = $r->url();
            if (str_contains($u, '/internal/weixin-bind/gate')) {
                return $this->companyDown ? Http::response('', 500)
                    : Http::response(['login_enabled' => $this->enabled, 'ticket_ok' => $this->ticketOk && ($r->data()['ticket'] ?? '') === 'TICKET', 'site' => 'https://site.test']);
            }
            if (str_contains($u, '/internal/weixin-credentials')) {
                return Http::response(['company_id' => self::CID, 'appid' => 'wx0123456789abcdef', 'appsecret' => str_repeat('a', 32), 'token' => null]);
            }
            if (str_contains($u, '/sns/oauth2/access_token')) {
                $this->codeExchanges++;

                return Http::response(['access_token' => 'x', 'openid' => 'OPENID']);
            }

            return Http::response(['message' => 'missing'], 404);
        });
    }

    private function authorizeUrl(string $redirect, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/wechat/authorize-url', ['company_id' => self::CID, 'redirect_uri' => $redirect, 'scope' => 'snsapi_base'] + $more);
    }

    private function bind(string $password, string $mobile = self::MOBILE, string $ticket = 'T1'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/wechat/oa-bindlogin', ['company_id' => self::CID, 'bind_ticket' => $ticket, 'mobile' => $mobile, 'password' => $password]);
    }

    private function putTicket(string $t = 'T1'): void
    {
        Cache::put('wechat_oa_bind_ticket:'.$t, ['openid' => 'OPENID', 'unionid' => null, 'company_id' => self::CID, 'expires_at' => time() + 300], 300);
    }

    public function test_everything_is_refused_when_login_is_off(): void
    {
        $this->enabled = false;
        $this->authorizeUrl('https://site.test/m/?cid=7')->assertStatus(403)->assertJsonPath('code', 'WECHAT_OA_LOGIN_DISABLED');
        $this->postJson('/api/v1/auth/wechat/oa-login', ['company_id' => self::CID, 'code' => 'C'])->assertStatus(403);
        $this->putTicket();
        $this->bind('whatever')->assertStatus(403);
        $this->assertSame(0, $this->codeExchanges);
    }

    public function test_refused_when_company_service_is_down(): void
    {
        $this->companyDown = true;
        $this->postJson('/api/v1/auth/wechat/oa-login', ['company_id' => self::CID, 'code' => 'C'])->assertStatus(503)->assertJsonPath('code', 'WECHAT_OA_LOGIN_UNAVAILABLE');
    }

    /** 测试票据只能换授权地址，不能登录 */
    public function test_test_ticket_only_opens_authorize_url(): void
    {
        $this->enabled = false;
        $this->ticketOk = true;
        $to = 'https://site.test/m/#/pages/login/wechat-test?ticket=TICKET';
        $this->authorizeUrl($to, ['test_ticket' => 'TICKET'])->assertOk();
        $this->authorizeUrl($to, ['test_ticket' => 'OTHER'])->assertStatus(403)->assertJsonPath('code', 'TICKET_EXPIRED');
        $this->authorizeUrl('https://evil.test/m/', ['test_ticket' => 'TICKET'])->assertStatus(422);
        $this->authorizeUrl($to)->assertStatus(403)->assertJsonPath('code', 'WECHAT_OA_LOGIN_DISABLED');
        $this->postJson('/api/v1/auth/wechat/oa-login', ['company_id' => self::CID, 'code' => 'C', 'test_ticket' => 'TICKET'])->assertStatus(403);
        $this->putTicket();
        $this->postJson('/api/v1/auth/wechat/oa-bindlogin', ['company_id' => self::CID, 'bind_ticket' => 'T1', 'mobile' => self::MOBILE, 'password' => 'x', 'test_ticket' => 'TICKET'])->assertStatus(403);
        $this->assertSame(0, $this->codeExchanges);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    /** @return list<array{string, bool}> */
    public static function redirects(): array
    {
        return [
            ['https://site.test/m/?cid=7#/pages/login/wechat-callback', true],
            ['https://SITE.test:443/m/', true],
            ['https://site.test/m/#/pages/login/wechat-test?ticket=abc', true],
            ['http://site.test/m/', false],
            ['https://site.test/', false],
            ['https://site.test/mm/', false],
            ['https://site.test/m/../admin', false],
            ['https://site.test/m/%2e%2e/admin', false],
            ['https://site.test:8443/m/', false],
            ['https://site.test.evil.test/m/', false],
            ['https://site.test@evil.test/m/', false],
            ['https://evil.test/m/?x=https://site.test/m/', false],
            ['https://evil.test\\@site.test/m/', false],
        ];
    }

    #[DataProvider('redirects')]
    public function test_redirect_must_be_our_own_h5(string $uri, bool $ok): void
    {
        $r = $this->authorizeUrl($uri);
        $this->assertSame($ok, $r->status() === 200, $uri.' → '.$r->status());
    }

    /** 换入口猜密码：失败次数和密码登录共用一个计数；换票据、锁住后输对都没用 */
    public function test_password_guessing_is_locked_together_with_login(): void
    {
        User::factory()->create(['mobile' => self::MOBILE, 'password' => Hash::make('right-pass-1')]);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/v1/auth/companies', ['username' => self::MOBILE, 'password' => 'bad-'.$i])->assertStatus(422);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->putTicket('T'.$i);
            $this->bind('bad-'.$i, self::MOBILE, 'T'.$i)->assertStatus(422)->assertSee('WECHAT_MOBILE_OR_PASSWORD_WRONG');
        }
        $this->putTicket('T9');
        $this->bind('right-pass-1', self::MOBILE, 'T9')->assertStatus(429)->assertJsonPath('code', 'AUTH_TOO_MANY_ATTEMPTS');
        $this->postJson('/api/v1/auth/companies', ['username' => self::MOBILE, 'password' => 'right-pass-1'])->assertStatus(429);
    }

    public function test_other_failures_do_not_lock_the_mobile(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->bind('x', self::MOBILE, 'no-such-ticket')->assertStatus(422)->assertSee('WECHAT_BIND_TICKET_INVALID');
        }
    }

    public function test_odd_mobile_spelling_is_refused(): void
    {
        $this->putTicket();
        $this->bind('x', '１３８００１３８６０１')->assertStatus(422)->assertJsonPath('code', 'WECHAT_MOBILE_FORMAT');
    }

    /** 输错一次之后接着输对，要能进；票据最多试 5 次 */
    public function test_wrong_password_keeps_the_ticket(): void
    {
        config(['jdy2.login_max_failures' => 100]);
        User::factory()->create(['mobile' => self::MOBILE, 'password' => Hash::make('right-pass-1')]);
        $this->putTicket();
        $this->bind('bad')->assertSee('WECHAT_MOBILE_OR_PASSWORD_WRONG');
        // 第二次不再是「票据失效」：密码对了，走到了绑定那一步（假的 company-service 没有实现绑定）
        $this->bind('right-pass-1')->assertStatus(422)->assertSee('WECHAT_BIND_FAILED');
        $this->putTicket('T5');
        for ($i = 0; $i < 5; $i++) {
            $this->bind('bad', self::MOBILE, 'T5')->assertSee('WECHAT_MOBILE_OR_PASSWORD_WRONG');
        }
        $this->bind('right-pass-1', self::MOBILE, 'T5')->assertSee('WECHAT_BIND_TICKET_INVALID');
    }

    public function test_connection_failure_does_not_expose_the_secret(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        config(['jdy2_weixin.api_base_url' => 'http://127.0.0.1:9']);
        try {
            app(\App\Domain\Auth\WechatSnsOAuthClient::class)->exchangeCode('wx0123456789abcdef', str_repeat('s', 32), 'CODE-1', 1);
            $this->fail('应当失败');
        } catch (\App\Domain\Auth\WechatOpenidExchangeException $e) {
            $this->assertStringNotContainsString(str_repeat('s', 32), $e->getMessage());
        }
    }
}
