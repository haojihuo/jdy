<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * SL 包：网关短信登录 / 找回密码转发（overlay 新增文件）。
 * 跑法（网关目录下）：php vendor/bin/phpunit --filter Jdy2SmsAuthGatewayTest。users-service 用 Http::fake 假装。
 */
class Jdy2SmsAuthGatewayTest extends TestCase
{
    /** AuthMeCache::revokeUser(42) 写的键（PREFIX + rev:u:42） */
    private const REVOKE_KEY = 'jdy2:me:rev:u:42';

    /** @var list<ClientRequest> */
    private array $calls = [];

    /** 线上的启动顺序（同 Jdy2PartnerGatewayTest）：先建 HTTP Kernel 再启动 Provider */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_guard.throttle' => 'off',
        ]);
        $this->calls = [];
    }

    /** @param  callable(ClientRequest): mixed  $reply */
    private function fakeUsers(callable $reply): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(function (ClientRequest $r) use ($reply) {
            $this->calls[] = $r;

            return $reply($r);
        });
    }

    public function test_routes_registered_and_public(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())->all();
        foreach (['POST api/v1/auth/sms/code', 'POST api/v1/auth/sms/companies', 'POST api/v1/auth/sms/login', 'POST api/v1/auth/sms/reset-password'] as $want) {
            $this->assertContains($want, $routes);
        }
        $this->assertContains('GET|HEAD api/v1/auth/sms/options', $routes);
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/auth/sms/') && $route->uri() !== 'api/v1/auth/sms/send') {
                foreach ($route->gatherMiddleware() as $mw) {
                    $this->assertStringNotContainsString('users.service.token.auth', (string) $mw, $route->uri().' 不应鉴权');
                }
            }
        }
    }

    public function test_code_forwards_whitelisted_fields_and_real_ip(): void
    {
        $this->fakeUsers(fn () => Http::response(['message' => '如该手机号已注册，将收到短信验证码', 'expires_in' => 300], 200));
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/v1/auth/sms/code', ['mobile' => ' 13800138001 ', 'scene' => 'login', 'evil' => 'x'], ['X-Jdy2-Client-Ip' => '1.2.3.4'])
            ->assertOk()->assertJsonPath('expires_in', 300);

        $this->assertCount(1, $this->calls);
        $c = $this->calls[0];
        $this->assertSame('http://users.stub/api/v1/auth/sms/code', $c->url());
        $this->assertSame(['mobile' => '13800138001', 'scene' => 'login'], $c->data());
        $this->assertSame(['203.0.113.7'], $c->header('X-Jdy2-Client-Ip'), '客户端自带的头被覆盖为真实连接地址');
    }

    public function test_status_and_retry_after_passed_through(): void
    {
        $this->fakeUsers(fn () => Http::response(['code' => 'SMS_TOO_FREQUENT', 'message' => '发送太频繁，请 42 秒后再试', 'retry_after' => 42], 429, ['Retry-After' => '42']));
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'login'])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_TOO_FREQUENT')->assertHeader('Retry-After', '42');

        $this->fakeUsers(fn () => Http::response(['code' => 'SMS_CHANNEL_UNAVAILABLE', 'message' => '短信服务未开通'], 503));
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'reset_password'])
            ->assertStatus(503)->assertJsonPath('message', '短信服务未开通');
    }

    public function test_login_and_companies_forward(): void
    {
        $this->fakeUsers(function (ClientRequest $r) {
            if (str_ends_with($r->url(), '/companies')) {
                return Http::response(['user_id' => 3, 'companies' => [['company_id' => 5, 'company_name' => 'A']], 'sms_login_ticket' => str_repeat('t', 48)]);
            }

            return Http::response(['user_id' => 3, 'company_id' => 5, 'token' => '9|abc', 'token_type' => 'Bearer']);
        });
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => '13800138001', 'code' => '123456'])->assertOk()->assertJsonPath('companies.0.company_id', 5);
        $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => str_repeat('t', 48), 'company_id' => 5, 'client' => 'h5'])->assertOk()->assertJsonPath('token', '9|abc');
        $this->assertSame(['sms_login_ticket' => str_repeat('t', 48), 'company_id' => 5, 'client' => 'h5'], $this->calls[1]->data());
    }

    public function test_form_encoded_body_from_h5_is_accepted(): void
    {
        $this->fakeUsers(fn () => Http::response(['message' => 'ok'], 200));
        $this->call('POST', '/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'login'], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_ACCEPT' => 'application/json'])
            ->assertOk();
        $this->assertSame(['mobile' => '13800138001', 'scene' => 'login'], $this->calls[0]->data());
        $this->assertTrue($this->calls[0]->isJson());
    }

    public function test_reset_success_revokes_gateway_cache_and_hides_user_id(): void
    {
        $this->fakeUsers(fn () => Http::response(['message' => '密码已重置，请使用新密码登录', 'revoked_user_id' => 42], 200));
        $this->assertNull(Cache::get(self::REVOKE_KEY));

        $res = $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => '13800138001', 'code' => '123456', 'password' => '  pass_with_spaces  '])->assertOk();
        $this->assertSame(['message' => '密码已重置，请使用新密码登录'], $res->json());
        $this->assertSame('  pass_with_spaces  ', $this->calls[0]->data()['password'], '密码原样转发，不 trim');
        $this->assertNotNull(Cache::get(self::REVOKE_KEY), '该用户的网关鉴权缓存已作废');
    }

    public function test_reset_failure_does_not_revoke(): void
    {
        $this->fakeUsers(fn () => Http::response(['code' => 'SMS_CODE_INVALID', 'message' => '验证码错误或已失效', 'revoked_user_id' => 42], 422));
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => '13800138001', 'code' => '123456', 'password' => 'abc123'])
            ->assertStatus(422)->assertJsonMissingPath('revoked_user_id');
        $this->assertNull(Cache::get(self::REVOKE_KEY));
    }

    public function test_users_unreachable_returns_503(): void
    {
        $this->fakeUsers(fn () => throw new ConnectionException('refused'));
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => '13800138001', 'code' => '123456'])
            ->assertStatus(503)->assertJsonPath('code', 'AUTH_SERVICE_UNAVAILABLE');

        $this->fakeUsers(fn () => Http::response('<html>502</html>', 502));
        $this->getJson('/api/v1/auth/sms/options')->assertStatus(503);
    }

    /** XS（RS P1-2）：AUTH_PUBLIC_SMS_FLOWS 没写时上游公开短信流程是关的，只有显式 on / true / 1 / yes 才开 */
    public function test_public_sms_flows_default_off(): void
    {
        $read = static function (?string $value): bool {
            $old = getenv('AUTH_PUBLIC_SMS_FLOWS');
            if ($value === null) {
                putenv('AUTH_PUBLIC_SMS_FLOWS');
                unset($_ENV['AUTH_PUBLIC_SMS_FLOWS'], $_SERVER['AUTH_PUBLIC_SMS_FLOWS']);
            } else {
                putenv('AUTH_PUBLIC_SMS_FLOWS='.$value);
                $_ENV['AUTH_PUBLIC_SMS_FLOWS'] = $_SERVER['AUTH_PUBLIC_SMS_FLOWS'] = $value;
            }
            try {
                return (bool) (require base_path('config/jdy2_guard.php'))['public_sms_flows'];
            } finally {
                if ($old === false) {
                    putenv('AUTH_PUBLIC_SMS_FLOWS');
                    unset($_ENV['AUTH_PUBLIC_SMS_FLOWS'], $_SERVER['AUTH_PUBLIC_SMS_FLOWS']);
                } else {
                    putenv('AUTH_PUBLIC_SMS_FLOWS='.$old);
                    $_ENV['AUTH_PUBLIC_SMS_FLOWS'] = $_SERVER['AUTH_PUBLIC_SMS_FLOWS'] = $old;
                }
            }
        };
        $this->assertFalse($read(null), '没写 = off');
        $this->assertFalse($read(''));
        $this->assertFalse($read('off'));
        $this->assertFalse($read('bogus'));
        $this->assertTrue($read('on'));
        $this->assertTrue($read('TRUE'));

        // 配置键整个缺失时，守卫也按关处理
        config(['jdy2_guard' => array_diff_key((array) config('jdy2_guard'), ['public_sms_flows' => true])]);
        $this->fakeUsers(fn () => Http::response(['message' => 'should not reach'], 200));
        $this->postJson('/api/v1/auth/sms/send', ['mobile' => '13800138001', 'scene' => 'register'])
            ->assertStatus(403)->assertJsonPath('code', 'PUBLIC_SMS_FLOW_CLOSED');
    }

    public function test_upstream_sms_send_still_governed_by_public_flow_switch(): void
    {
        config(['jdy2_guard.public_sms_flows' => false]);
        $this->fakeUsers(fn () => Http::response(['message' => 'should not reach'], 200));
        $this->postJson('/api/v1/auth/sms/send', ['mobile' => '13800138001', 'scene' => 'reset_password'])
            ->assertStatus(403)->assertJsonPath('code', 'PUBLIC_SMS_FLOW_CLOSED');
        // 新接口不受这个开关影响（由 users-service 的 JDY2_SMS_* 开关管）
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'reset_password'])->assertOk();
    }
}
