<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（SL 包）：短信验证码登录 / 短信找回密码。
 * 跑法：php vendor/bin/phpunit --filter Jdy2SmsAuthTest（需要 27-sms-auth.mjs 打上 Provider 注册、迁移 2026_12_10_300001）。
 * 短信通道用 Http::fake 假装短信宝（sms.test），从假通道收到的正文里取验证码；不真实发短信。
 */
class Jdy2SmsAuthTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '13800138001';

    private const STRANGER = '13900139002';

    /** @var list<array{mobile: string, text: string}> */
    private array $sms = [];

    /** @var list<array<string, mixed>> */
    private array $gatewayRevokes = [];

    private string $smsReply = '0';

    private int $smsStatus = 200;

    /** 短信通道「连不上」：假通道抛 Guzzle 的连接异常（文案里带完整 URL，和线上 cURL error 6 一样） */
    private bool $smsConnectFails = false;

    /** @var list<string> 测试期间写出的应用日志（消息 + 上下文） */
    private array $logLines = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jdy2_sms_auth.login_enabled' => true,
            'jdy2_sms_auth.reset_enabled' => true,
            'jdy2_sms_auth.send_after_response' => false,
            'jdy2_sms_auth.mobile_daily_max' => 10,
            'jdy2_sms_auth.ip_hourly_max' => 20,
            'jdy2_sms_auth.verify_ip_hourly_max' => 60,
            'sms.driver' => 'smsbao',
            'sms.smsbao.user' => 'fake-user',
            'sms.smsbao.password' => 'fake-pass',
            'sms.smsbao.endpoint' => 'http://sms.test/sms',
            'sms.smsbao.signature' => '测试',
            'sms.fixed_code' => null,
            'jdy2.gateway_url' => 'http://gateway.test',
            'jdy2_billing.enabled' => false,
            'services.internal.token' => '',
        ]);
        $this->sms = [];
        $this->gatewayRevokes = [];
        $this->logLines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e): void {
            $this->logLines[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
        Http::fake(function (ClientRequest $r) {
            $url = $r->url();
            if (str_contains($url, 'sms.test')) {
                if ($this->smsConnectFails) {
                    throw new \GuzzleHttp\Exception\ConnectException(
                        'cURL error 6: Could not resolve host: sms.test (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '.$url,
                        new \GuzzleHttp\Psr7\Request('GET', $url)
                    );
                }
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $this->sms[] = ['mobile' => (string) ($q['m'] ?? ''), 'text' => (string) ($q['c'] ?? '')];

                return Http::response($this->smsReply, $this->smsStatus);
            }
            if (str_contains($url, 'gateway.test')) {
                $this->gatewayRevokes[] = $r->data();

                return Http::response(['ok' => true], 200);
            }
            if (preg_match('#company\.test/api/v1/internal/companies/(\d+)/summary#', $url, $m)) {
                return Http::response(['id' => (int) $m[1], 'name' => 'Co '.$m[1], 'status' => 'active']);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    // ---------- 开关 / 通道 ----------

    public function test_options_reflect_switches_and_channel(): void
    {
        $this->getJson('/api/v1/auth/sms/options')->assertOk()->assertJson([
            'sms_login' => true, 'sms_reset_password' => true, 'channel_ready' => true, 'code_length' => 6, 'resend_seconds' => 60,
        ]);
        config(['jdy2_sms_auth.login_enabled' => false, 'sms.smsbao.password' => '']);
        $this->getJson('/api/v1/auth/sms/options')->assertOk()->assertJson(['sms_login' => false, 'channel_ready' => false]);
    }

    public function test_feature_disabled_returns_403(): void
    {
        config(['jdy2_sms_auth.login_enabled' => false]);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])
            ->assertStatus(403)->assertJsonPath('code', 'SMS_FEATURE_DISABLED');
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => '123456'])->assertStatus(403);
        config(['jdy2_sms_auth.reset_enabled' => false]);
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => '123456', 'password' => 'abc12345'])
            ->assertStatus(403)->assertJsonPath('code', 'SMS_FEATURE_DISABLED');
    }

    public function test_channel_not_configured_returns_clear_error(): void
    {
        config(['sms.driver' => 'log', 'jdy2_sms_auth.allow_log_channel' => false]);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'SMS_CHANNEL_UNAVAILABLE')
            ->assertJsonPath('message', '短信服务未开通');
        $this->assertSame(0, DB::table('jdy2_sms_auth_codes')->count());

        config(['sms.driver' => 'smsbao', 'sms.smsbao.user' => '']);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'reset_password'])->assertStatus(503);

        // 生产环境下，log 驱动无论怎么配都不算开通
        config(['sms.driver' => 'log', 'jdy2_sms_auth.allow_log_channel' => true]);
        $this->app['env'] = 'production';
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertStatus(503);
        $this->app['env'] = 'testing';
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk();
        $this->assertSame([], $this->sms);
    }

    public function test_invalid_scene_rejected(): void
    {
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'change_password'])->assertStatus(422); // register 场景由 PR2 包加上（见 Jdy2SmsRegisterTest）
    }

    // ---------- 不泄露是否注册 ----------

    public function test_registered_and_unregistered_get_identical_response(): void
    {
        $this->makeUser();
        $a = $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk();
        $b = $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::STRANGER, 'scene' => 'login'])->assertOk();
        $this->assertSame($a->json(), $b->json());
        $this->assertSame('如该手机号已注册，将收到短信验证码', $a->json('message'));
        $this->assertSame(300, $a->json('expires_in'));

        $this->assertCount(1, $this->sms, '未注册的号码不发短信');
        $this->assertSame(self::MOBILE, $this->sms[0]['mobile']);
        $this->assertMatchesRegularExpression('/验证码为\d{6}，有效期5分钟/u', $this->sms[0]['text']);
        $this->assertSame(1, DB::table('jdy2_sms_auth_codes')->where('mobile', self::STRANGER)->where('ghost', true)->count());

        // 冷却对两者表现一致
        $c = $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'reset_password'])->assertStatus(429);
        $d = $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::STRANGER, 'scene' => 'reset_password'])->assertStatus(429);
        $this->assertSame($c->json('code'), $d->json('code'));
        $this->assertSame('SMS_TOO_FREQUENT', $c->json('code'));
    }

    public function test_unregistered_verify_behaves_like_wrong_code(): void
    {
        $this->makeUser();
        $this->sendCode(self::MOBILE, 'login');
        $this->sendCode(self::STRANGER, 'login');
        $seqA = [];
        $seqB = [];
        for ($i = 0; $i < 6; $i++) {
            $ra = $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => '000000']);
            $rb = $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::STRANGER, 'code' => '000000']);
            $seqA[] = [$ra->status(), $ra->json('code'), $ra->json('message')];
            $seqB[] = [$rb->status(), $rb->json('code'), $rb->json('message')];
        }
        // 实际验证码恰好是 000000 的概率极小；那种情况下这个断言会误报，重跑即可
        $this->assertSame($seqA, $seqB);
        $this->assertSame([422, 'SMS_CODE_INVALID', '验证码错误或已失效'], $seqA[0]);
        $this->assertSame([429, 'SMS_CODE_ATTEMPTS_EXCEEDED', '验证码错误次数过多，请重新获取验证码'], $seqA[4]);
        $this->assertSame(422, $seqA[5][0]);
    }

    // ---------- 频控 ----------

    public function test_same_mobile_cooldown_60_seconds(): void
    {
        $this->makeUser();
        $this->sendCode(self::MOBILE, 'login');
        $r = $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertStatus(429);
        $this->assertSame('SMS_TOO_FREQUENT', $r->json('code'));
        $this->assertGreaterThan(0, (int) $r->json('retry_after'));
        $this->assertLessThanOrEqual(60, (int) $r->json('retry_after'));
        $this->travel(59)->seconds();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertStatus(429);
        $this->travel(2)->seconds();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk();
        $this->assertCount(2, $this->sms);
    }

    public function test_same_mobile_daily_limit(): void
    {
        config(['jdy2_sms_auth.mobile_daily_max' => 3]);
        $this->makeUser();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk();
            $this->travel(61)->seconds();
        }
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_DAILY_LIMIT');
        // 未注册号码同样受限
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::STRANGER, 'scene' => 'login'])->assertOk();
            $this->travel(61)->seconds();
        }
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::STRANGER, 'scene' => 'login'])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_DAILY_LIMIT');
        $this->travel(1)->days();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk();
        $this->assertCount(4, $this->sms);
    }

    public function test_same_ip_hourly_limit(): void
    {
        config(['jdy2_sms_auth.ip_hourly_max' => 2]);
        $ip = ['X-Jdy2-Client-Ip' => '203.0.113.9'];
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000001', 'scene' => 'login'], $ip)->assertOk();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000002', 'scene' => 'login'], $ip)->assertOk();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000003', 'scene' => 'login'], $ip)
            ->assertStatus(429)->assertJsonPath('code', 'SMS_IP_LIMIT');
        // 别的 IP 不受影响
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000003', 'scene' => 'login'], ['X-Jdy2-Client-Ip' => '203.0.113.10'])->assertOk();
        $this->travel(61)->minutes();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000004', 'scene' => 'login'], $ip)->assertOk();
    }

    public function test_client_ip_header_only_trusted_from_loopback(): void
    {
        config(['jdy2_sms_auth.ip_hourly_max' => 1]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000001', 'scene' => 'login'], ['X-Jdy2-Client-Ip' => '203.0.113.1'])->assertOk();
        // 换一个伪造的头也还是按连接地址 198.51.100.7 计数
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000002', 'scene' => 'login'], ['X-Jdy2-Client-Ip' => '203.0.113.2'])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_IP_LIMIT');
        $this->assertSame(1, DB::table('jdy2_sms_auth_codes')->where('client_ip', '198.51.100.7')->count());
        $this->assertSame(0, DB::table('jdy2_sms_auth_codes')->where('client_ip', 'like', '203.0.113.%')->count());
    }

    // ---------- 验证码本身 ----------

    public function test_code_six_digits_expires_after_five_minutes(): void
    {
        $this->makeUser();
        $code = $this->sendCode(self::MOBILE, 'login');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->travel(301)->seconds();
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');
    }

    public function test_five_wrong_attempts_invalidate_code(): void
    {
        $this->makeUser();
        $code = $this->sendCode(self::MOBILE, 'login');
        $wrong = $code === '111111' ? '222222' : '111111';
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $wrong])
                ->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');
        }
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $wrong])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_CODE_ATTEMPTS_EXCEEDED');
        // 作废之后正确的码也不行
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');
    }

    public function test_code_is_single_use_and_scene_bound(): void
    {
        $this->makeUser();
        $code = $this->sendCode(self::MOBILE, 'reset_password');
        // 找回密码的码不能拿来登录
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])->assertStatus(422);
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'newpass123'])->assertOk();
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'other12345'])->assertStatus(422);
    }

    public function test_verify_failures_limited_per_ip(): void
    {
        config(['jdy2_sms_auth.verify_ip_hourly_max' => 3]);
        $ip = ['X-Jdy2-Client-Ip' => '203.0.113.50'];
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/sms/companies', ['mobile' => '1370000000'.$i, 'code' => '123456'], $ip)->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => '13700000009', 'code' => '123456'], $ip)
            ->assertStatus(429)->assertJsonPath('code', 'SMS_VERIFY_TOO_MANY');
    }

    public function test_fixed_code_never_accepted(): void
    {
        config(['sms.fixed_code' => '123456', 'sms.driver' => 'smsbao']);
        $this->makeUser();
        $code = $this->sendCode(self::MOBILE, 'login');
        if ($code === '123456') {
            $this->markTestSkipped('随机码恰好等于固定码（百万分之一）');
        }
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => '123456'])->assertStatus(422);
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])->assertOk();
    }

    public function test_provider_clears_fixed_code_when_feature_on(): void
    {
        config(['sms.fixed_code' => '654321']);
        (new \App\Providers\Jdy2SmsAuthServiceProvider($this->app))->boot();
        $this->assertNull(config('sms.fixed_code'));
    }

    // ---------- 验证码登录 ----------

    public function test_sms_login_pc_and_h5(): void
    {
        $user = $this->makeUser([5, 7]);

        $code = $this->sendCode(self::MOBILE, 'login');
        $res = $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])->assertOk();
        $this->assertSame([5, 7], array_column($res->json('companies'), 'company_id'));
        $ticket = (string) $res->json('sms_login_ticket');
        $this->assertGreaterThanOrEqual(40, strlen($ticket));

        // 不在列表里的企业：拒绝，但票据还能用
        $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => $ticket, 'company_id' => 99, 'client' => 'h5'])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_NOT_IN_COMPANY');
        $login = $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => $ticket, 'company_id' => '7', 'client' => 'h5'])->assertOk();
        $this->assertSame(7, $login->json('company_id'));
        $this->assertNotEmpty($login->json('token'));
        $this->assertSame('auth:h5', $user->tokens()->latest('id')->value('name'));
        // 票据一次性
        $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => $ticket, 'company_id' => 5, 'client' => 'h5'])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_LOGIN_TICKET_INVALID');

        // 新 token 可用
        $this->withHeader('Authorization', 'Bearer '.$login->json('token'))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('company_id', 7);
        $this->flushHeaders();

        // PC 端
        $this->travel(61)->seconds();
        $code = $this->sendCode(self::MOBILE, 'login');
        $ticket = (string) $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])->json('sms_login_ticket');
        $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => $ticket, 'company_id' => 5, 'client' => 'pc'])
            ->assertOk()->assertJsonPath('company_id', 5);
        $this->assertSame('auth:pc', $user->tokens()->latest('id')->value('name'));

        // 不认识的 client
        $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => $ticket, 'company_id' => 5, 'client' => 'bogus'])->assertStatus(422);

        $this->assertSame(2, DB::table('jdy2_sms_auth_logs')->where('event', 'login')->where('result', 'token_issued')->count());
    }

    public function test_sms_login_frozen_account_refused(): void
    {
        $user = $this->makeUser([5]);
        $user->forceFill(['status' => 2])->save();
        $code = $this->sendCode(self::MOBILE, 'login');
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_ACCOUNT_FROZEN');
    }

    public function test_bad_ticket_rejected(): void
    {
        $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => str_repeat('x', 48), 'company_id' => 5, 'client' => 'pc'])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_LOGIN_TICKET_INVALID');
    }

    // ---------- 找回密码 ----------

    public function test_reset_password_revokes_all_tokens(): void
    {
        $user = $this->makeUser([5]);
        $user->forceFill(['must_change_password' => true])->save();
        $user->createToken('auth:pc');
        $user->createToken('auth:h5');
        $user->createToken('prelogin:pc');
        $this->assertSame(3, $user->tokens()->count());

        $code = $this->sendCode(self::MOBILE, 'reset_password');
        $r = $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'brandnew99'])->assertOk();
        $this->assertSame('密码已重置，请使用新密码登录', $r->json('message'));
        $this->assertSame((int) $user->id, $r->json('revoked_user_id'));

        $user->refresh();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(Hash::check('brandnew99', $user->password));
        $this->assertFalse((bool) $user->must_change_password);
        $this->assertContains(['user_id' => (int) $user->id], $this->gatewayRevokes);

        // 新密码能登录
        $this->postJson('/api/v1/auth/login', ['username' => self::MOBILE, 'password' => 'brandnew99', 'company_id' => 5])->assertOk();
    }

    public function test_reset_password_for_unregistered_mobile_looks_like_wrong_code(): void
    {
        $this->sendCode(self::STRANGER, 'reset_password');
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::STRANGER, 'code' => '123456', 'password' => 'brandnew99'])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');
        $this->assertSame([], $this->sms);
    }

    public function test_reset_password_rule(): void
    {
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => '123456', 'password' => '12'])->assertStatus(422);
    }

    /** XC：弱密码检查跟开关走，缺省关；开了在验码之前拒绝，不消耗验证码 */
    public function test_weak_password_follows_switch(): void
    {
        $body = ['mobile' => self::MOBILE, 'code' => '123456', 'password' => '123456'];
        config(['jdy2.weak_password_guard' => true, 'jdy2_sms_auth.register_enabled' => true]);
        $this->postJson('/api/v1/auth/sms/reset-password', $body)->assertStatus(422)->assertJsonPath('code', 'AUTH_PASSWORD_WEAK');
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::STRANGER, 'code' => '123456', 'password' => '123456'])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_PASSWORD_WEAK');
        config(['jdy2.weak_password_guard' => false]);
        $this->postJson('/api/v1/auth/sms/reset-password', $body)->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');
    }

    // ---------- 审计 ----------

    public function test_audit_rows_written_without_secrets(): void
    {
        $this->makeUser([5]);
        $code = $this->sendCode(self::MOBILE, 'reset_password');
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'brandnew99'])->assertOk();
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::STRANGER, 'scene' => 'login'])->assertOk();

        $rows = DB::table('jdy2_sms_auth_logs')->orderBy('id')->get();
        $events = $rows->map(fn ($r) => $r->event.':'.$r->result)->all();
        $this->assertSame(['send:accepted', 'deliver:sent', 'verify:ok', 'reset:password_reset', 'send:accepted_unregistered'], $events);
        $dump = json_encode($rows->all(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::MOBILE, $dump);
        $this->assertStringNotContainsString($code, $dump);
        $this->assertStringNotContainsString('brandnew99', $dump);
        $this->assertSame('138****8001', $rows[0]->mobile_masked);
        $this->assertSame('127.0.0.1', $rows[0]->client_ip);
        // 验证码表里也只有哈希
        $this->assertStringNotContainsString($code, json_encode(DB::table('jdy2_sms_auth_codes')->get()->all()));
    }

    public function test_delivery_failure_is_audited_and_code_voided(): void
    {
        $this->makeUser();
        $this->smsReply = '41'; // 短信宝「余额不足」
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk()
            ->assertJsonPath('message', '如该手机号已注册，将收到短信验证码');
        $this->assertSame(1, DB::table('jdy2_sms_auth_logs')->where('event', 'deliver')->where('result', 'failed')->count());
        $this->assertSame(0, DB::table('jdy2_sms_auth_codes')->whereNull('used_at')->count());
    }

    // ---------- XS：异常不落口令 / 地址 / 完整手机号（RS P1-1） ----------

    public function test_channel_connection_failure_audit_and_logs_have_no_secrets(): void
    {
        config(['sms.smsbao.password' => 'f0e1d2c3b4a5968778695a4b3c2d1e0f']);
        $this->makeUser();
        $this->smsConnectFails = true;
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk()
            ->assertJsonPath('message', '如该手机号已注册，将收到短信验证码');

        $row = DB::table('jdy2_sms_auth_logs')->where('event', 'deliver')->where('result', 'failed')->first();
        $this->assertNotNull($row);
        $this->assertMatchesRegularExpression('/^channel_connect_failed:/', (string) $row->detail);
        $dump = json_encode(DB::table('jdy2_sms_auth_logs')->get()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ."\n".implode("\n", $this->logLines);
        foreach (['f0e1d2c3b4a5968778695a4b3c2d1e0f', 'fake-user', self::MOBILE, 'sms.test', 'p=', 'm=', 'u='] as $secret) {
            $this->assertStringNotContainsString($secret, $dump, "审计 / 日志里出现了 {$secret}");
        }
        $this->assertSame(0, DB::table('jdy2_sms_auth_codes')->whereNull('used_at')->count(), '发送失败的码作废');
    }

    public function test_channel_http_error_logs_masked_mobile_only(): void
    {
        $this->makeUser();
        $this->smsStatus = 500;
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'login'])->assertOk();
        $row = DB::table('jdy2_sms_auth_logs')->where('event', 'deliver')->where('result', 'failed')->first();
        $this->assertNotNull($row);
        $this->assertMatchesRegularExpression('/^channel_(rejected|http_error):/', (string) $row->detail);
        // 上游 SmsBaoSender 的 warning 日志经 27-sms-auth.mjs 改成掩码
        $joined = implode("\n", $this->logLines);
        $this->assertStringNotContainsString(self::MOBILE, $joined);
        $this->assertStringContainsString('138****8001', $joined);
    }

    public function test_sanitize_strips_urls_query_secrets_and_mobiles(): void
    {
        $raw = 'cURL error 28: timeout for http://api.smsbao.com/sms?u=demo&p=0123456789abcdef0123456789abcdef&m=13800138000&c=%E3%80 user=bob m=13912345678';
        $clean = \App\Jdy2SmsAuth\SmsAuthAudit::sanitize($raw);
        foreach (['smsbao.com', 'demo', '0123456789abcdef0123456789abcdef', '13800138000', '13912345678', 'bob'] as $bad) {
            $this->assertStringNotContainsString($bad, $clean);
        }
    }

    // ---------- XS：同号 24 小时验错总上限（RS P1-3） ----------

    public function test_mobile_verify_cap_locks_mobile_for_24h_same_for_unregistered(): void
    {
        config(['jdy2_sms_auth.mobile_verify_daily_max' => 7]);
        $this->makeUser();
        $seq = [];
        foreach ([self::MOBILE, self::STRANGER] as $mobile) {
            $s = [];
            $this->sendCode($mobile, 'login');
            for ($i = 0; $i < 5; $i++) {
                $r = $this->postJson('/api/v1/auth/sms/companies', ['mobile' => $mobile, 'code' => '000000']);
                $s[] = [$r->status(), $r->json('code')];
            }
            $this->travel(61)->seconds();
            $this->sendCode($mobile, 'reset_password');
            for ($i = 0; $i < 3; $i++) {
                $r = $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => $mobile, 'code' => '000000', 'password' => 'abc12345']);
                $s[] = [$r->status(), $r->json('code')];
            }
            $this->travel(61)->seconds();
            $r = $this->postJson('/api/v1/auth/sms/code', ['mobile' => $mobile, 'scene' => 'login']);
            $s[] = [$r->status(), $r->json('code'), $r->json('message')];
            $seq[$mobile] = $s;
        }
        // 已注册 / 未注册逐字相同
        $this->assertSame($seq[self::MOBILE], $seq[self::STRANGER]);
        $a = $seq[self::MOBILE];
        $this->assertSame([422, 'SMS_CODE_INVALID'], $a[0]);
        $this->assertSame([429, 'SMS_CODE_ATTEMPTS_EXCEEDED'], $a[4]);
        $this->assertSame([422, 'SMS_CODE_INVALID'], $a[6]);     // 第 7 次错：到上限
        $this->assertSame(429, $a[7][0]);                         // 第 8 次：冻结
        $this->assertSame('SMS_MOBILE_LOCKED', $a[7][1]);
        $this->assertSame('SMS_MOBILE_LOCKED', $a[8][1]);         // 发码也拒绝
        $this->assertCount(2, $this->sms, '冻结后不再发短信');

        // 冻结期内即使拿到正确的码也不认：把最后一条码（冻结时已作废）改回「未使用、未过期」来模拟手里还有一条有效的码
        $code = $this->sms[1]['text'];
        preg_match('/验证码为(\d{6})/u', $code, $m);
        $id = DB::table('jdy2_sms_auth_codes')->where('mobile', self::MOBILE)->orderByDesc('id')->value('id');
        DB::table('jdy2_sms_auth_codes')->where('id', $id)->update(['used_at' => null, 'expires_at' => now()->addMinutes(5)]);
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => $m[1], 'password' => 'abc12345'])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_MOBILE_LOCKED');
        $this->assertGreaterThan(0, DB::table('jdy2_sms_auth_logs')->where('result', 'mobile_locked_now')->count());

        // 24 小时后恢复
        $this->travel(1)->days();
        $code = $this->sendCode(self::MOBILE, 'login');
        $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])->assertOk();
    }

    // ---------- XS：IPv6 按 /64 分桶（RS P2-1） ----------

    public function test_ipv6_addresses_in_same_64_share_ip_limit(): void
    {
        config(['jdy2_sms_auth.ip_hourly_max' => 2]);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000001', 'scene' => 'login'], ['X-Jdy2-Client-Ip' => '2001:db8:1:2::a'])->assertOk();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000002', 'scene' => 'login'], ['X-Jdy2-Client-Ip' => '2001:db8:1:2:ffff::1'])->assertOk();
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000003', 'scene' => 'login'], ['X-Jdy2-Client-Ip' => '2001:db8:1:2:abcd:1:2:3'])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_IP_LIMIT');
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13700000003', 'scene' => 'login'], ['X-Jdy2-Client-Ip' => '2001:db8:1:3::1'])->assertOk();
        $this->assertSame('2001:db8:1:2::/64', \App\Jdy2SmsAuth\SmsAuthService::ipBucket('2001:0db8:0001:0002:ffff:0:0:1'));
        $this->assertSame('1.2.3.4', \App\Jdy2SmsAuth\SmsAuthService::ipBucket('::ffff:1.2.3.4'));
        $this->assertSame('203.0.113.9', \App\Jdy2SmsAuth\SmsAuthService::ipBucket('203.0.113.9'));
    }

    // ---------- XS：平台企业不能只凭短信进入 / 找回（RS P2-5） ----------

    public function test_platform_company_excluded_from_sms_login_and_reset(): void
    {
        $user = $this->makeUser([1, 5]);
        $code = $this->sendCode(self::MOBILE, 'login');
        $res = $this->postJson('/api/v1/auth/sms/companies', ['mobile' => self::MOBILE, 'code' => $code])->assertOk();
        $this->assertSame([5], array_column($res->json('companies'), 'company_id'));
        $this->postJson('/api/v1/auth/sms/login', ['sms_login_ticket' => $res->json('sms_login_ticket'), 'company_id' => 1, 'client' => 'pc'])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_NOT_IN_COMPANY');

        $this->travel(61)->seconds();
        $code = $this->sendCode(self::MOBILE, 'reset_password');
        $this->postJson('/api/v1/auth/sms/reset-password', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'brandnew99'])
            ->assertStatus(403)->assertJsonPath('code', 'SMS_RESET_NOT_ALLOWED');
        $this->assertTrue(Hash::check('secret123', $user->fresh()->password));
    }

    // ---------- helpers ----------

    /** @param  list<int>  $companies */
    private function makeUser(array $companies = [5]): User
    {
        $user = User::factory()->create(['username' => 'sl_user', 'mobile' => self::MOBILE, 'password' => 'secret123']);
        foreach ($companies as $cid) {
            UserCompany::query()->create(['user_id' => $user->id, 'company_id' => $cid]);
        }

        return $user;
    }

    private function sendCode(string $mobile, string $scene): string
    {
        $before = count($this->sms);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => $mobile, 'scene' => $scene])->assertOk();
        if (count($this->sms) === $before) {
            return '';
        }
        $text = $this->sms[count($this->sms) - 1]['text'];
        $this->assertSame(1, preg_match('/验证码为(\d{6})/u', $text, $m), $text);

        return $m[1];
    }
}
