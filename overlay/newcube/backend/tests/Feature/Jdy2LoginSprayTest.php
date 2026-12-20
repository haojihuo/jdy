<?php

namespace Tests\Feature;

use App\Support\Jdy2\AuthMeCache;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * XG：同一来源撞很多账号、公众号会话的限制、几台网关共用缓存时的吊销。users-service 是假的。
 */
class Jdy2LoginSprayTest extends TestCase
{
    private ?string $scope = null;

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
        Cache::flush();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.billing_url' => 'http://billing.stub', 'atomic.billing_enforce' => false, 'jdy2_log.enabled' => false, 'jdy2_guard.throttle' => 'enforce',
            'jdy2_guard.initial_password' => '123456', 'jdy2_guard.throttle_limits.login_ip_per_min' => 10000,
            'jdy2_guard.spray_limits' => ['initial' => [[3600, 5, 8]], 'failed' => [[3600, 4, 6]], 'all' => [[600, 50, 100]]],
            'jdy2_guard.spray_alert_per_hour' => ['initial' => 10, 'failed' => 10],
        ]);
        Http::fake(function (ClientRequest $r) {
            if (str_contains($r->url(), '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业成员', 'company_status' => 'active'] + ($this->scope ? ['session_scope' => $this->scope] : []));
            }
            if (str_contains($r->url(), '/auth/login')) {
                $p = $r['password'];

                return $p === 'down' ? Http::response([], 500)
                    : ($p === 'wrong1' || ($p === '123456' && str_ends_with((string) $r['username'], '9'))
                        ? Http::response(['code' => 'VALIDATION_FAILED', 'errors' => ['username' => ['AUTH_INVALID_CREDENTIALS']]], 422)
                        : Http::response(['token' => 't', 'user_id' => 1, 'company_id' => 12, 'must_change_password' => $p === '123456']));
            }

            return Http::response(['ok' => true]);
        });
    }

    private function login(int $n, string $password = '123456', string $ip = '203.0.113.10'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/v1/auth/login', ['username' => '138'.str_pad((string) $n, 8, '0', STR_PAD_LEFT), 'password' => $password, 'company_id' => 12]);
    }

    /** 攻击：同一 IP 用初始密码一个个试 */
    public function test_one_ip_trying_the_initial_password_on_many_accounts(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->login($i)->assertOk();
        }
        $this->login(6)->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_ATTEMPTS')->assertJsonPath('message', fn ($m) => str_contains($m, '短信验证码'));
        $this->login(1)->assertOk(); // 已经数过的人照常
        $this->login(7, 'MyOwnPass1')->assertOk(); // 用自己密码的同事照常
        $this->login(6, '123456', '198.51.100.7')->assertOk(); // 别的网络照常
    }

    /** 换同一网段的 IP 接着试，也会停下来 */
    public function test_same_subnet_is_counted_together(): void
    {
        $ok = 0;
        for ($i = 1; $i <= 12; $i++) {
            $ok += $this->login($i, '123456', '203.0.113.'.$i)->getStatusCode() === 200 ? 1 : 0;
        }
        $this->assertSame(8, $ok);
    }

    /** 误伤：一个办公室里有人批量输错，天天在这里上班的人照常登录 */
    public function test_people_who_logged_in_here_before_are_not_blocked(): void
    {
        $this->login(100, 'MyOwnPass1')->assertOk();
        for ($i = 1; $i <= 4; $i++) {
            $this->login($i, 'wrong1')->assertStatus(422);
        }
        $this->login(5, 'wrong1')->assertStatus(429);
        $this->login(101, 'MyOwnPass1')->assertStatus(429); // 第一次在这里登录的，先用短信
        $this->login(100, 'MyOwnPass1')->assertOk();
        $this->travel(61)->minutes();
        $this->login(101, 'MyOwnPass1')->assertOk();
    }

    public function test_same_person_retrying_and_server_errors_do_not_count(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->login(1, 'wrong1')->assertStatus(422);
        }
        for ($i = 10; $i < 30; $i++) {
            $this->login($i, 'down');
        }
        $this->login(40)->assertOk();
    }

    public function test_platform_wide_alert_once(): void
    {
        Log::spy();
        for ($i = 1; $i <= 14; $i++) {
            $this->login($i, '123456', "10.$i.0.1");
        }
        Log::shouldHaveReceived('critical')->withArgs(fn ($m, $c = []) => $m === 'jdy2_guard.login_spray_alert' && $c['kind'] === 'initial')->once();
    }

    /** 缺省上限：200 人的公司开通当天集中首次登录，按小时算够用的是 150 人 */
    public function test_default_limits_leave_room_for_an_office(): void
    {
        $cfg = require config_path('jdy2_guard.php');
        $this->assertGreaterThanOrEqual(150, $cfg['spray_limits']['initial'][0][1]);
        $this->assertSame('123456', $cfg['initial_password']);
    }

    public function test_wechat_session_cannot_make_a_bind_qr_code(): void
    {
        $h = ['Authorization' => 'Bearer 9|xg', 'Accept' => 'application/json'];
        $this->scope = 'wechat_oa';
        $this->withHeaders($h)->postJson('/api/v1/weixin/member-bind/ticket', ['redirect_uri' => 'https://x.test'])->assertForbidden()->assertJsonPath('code', 'WECHAT_SESSION_LIMITED');
        $this->withHeaders($h)->getJson('/api/v1/weixin/member-bind/me')->assertOk();
        $this->scope = null;
        Cache::flush();
        $this->withHeaders($h)->postJson('/api/v1/weixin/member-bind/ticket', ['redirect_uri' => 'https://x.test'])->assertOk();
    }

    /** 两台网关共用缓存、钟差 2 秒：快的那台写的缓存，慢的那台吊销后也要作废；过了头几秒新取的照常能缓存 */
    public function test_revocation_survives_clock_skew_between_gateways(): void
    {
        $body = ['user_id' => 5, 'company_id' => 12];
        AuthMeCache::putOk('Bearer fast', $body, 15, microtime(true) + 2);
        AuthMeCache::revokeUser(5);
        $this->assertNull(AuthMeCache::get('Bearer fast'));
        AuthMeCache::putOk('Bearer later', $body, 15, microtime(true) + 4);
        $this->assertNotNull(AuthMeCache::get('Bearer later'));
    }

    /** RT1：网关自己不能再按账号锁，不然外人输错 10 次就把本人锁住 */
    public function test_a_stranger_cannot_lock_an_account_at_the_gateway(): void
    {
        config(['jdy2_guard.throttle_limits.login_account_fails' => 10]);
        for ($i = 0; $i < 15; $i++) {
            $this->login(1, 'wrong1', '198.51.100.66');
        }
        $this->login(1, 'MyOwnPass1')->assertOk();
    }

    /** 登录成功才下发设备号；带着它再来，转给 users-service 的还是同一个。输错的不下发，自己编的格式不认 */
    public function test_device_cookie(): void
    {
        $this->assertNull($this->login(1, 'wrong1')->getCookie('jdy2_dev', false));
        $c = $this->login(1, 'MyOwnPass1')->getCookie('jdy2_dev', false);
        $this->assertNotNull($c);
        $this->assertTrue($c->isHttpOnly());
        $this->assertSame('/api/v1/auth', $c->getPath());
        $sent = static fn (): string => Http::recorded(static fn ($r) => str_contains($r->url(), '/auth/login'))->last()[0]->header('X-Jdy2-Device')[0];
        $this->call('POST', '/api/v1/auth/login', ['username' => '13800000001', 'password' => 'MyOwnPass1', 'company_id' => 12], ['jdy2_dev' => $c->getValue()], [], ['HTTP_X_JDY2_DEVICE' => str_repeat('c', 48), 'HTTP_ACCEPT' => 'application/json'])->assertOk();
        $this->assertSame($c->getValue(), $sent());
        $this->call('POST', '/api/v1/auth/login', ['username' => '13800000001', 'password' => 'MyOwnPass1', 'company_id' => 12], ['jdy2_dev' => 'x'], [], ['HTTP_ACCEPT' => 'application/json'])->assertOk();
        $this->assertNotSame($c->getValue(), $sent());
        $this->assertNotSame('x', $sent());
    }
}
