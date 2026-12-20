<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（PR2 包，服务商推广）：短信 register 场景 + POST /api/v1/auth/sms/register。
 * 跑法：php vendor/bin/phpunit --filter Jdy2SmsRegisterTest。短信通道 Http::fake 假装短信宝（sms.test）。
 * 邀请票据 / 注册模式 invite_only 的判断在网关（Jdy2ReferralCaptureTest），这里只测 users-service 的开关和注册本身。
 */
class Jdy2SmsRegisterTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '13700137001';

    private const REGISTERED = '13800138001';

    /** @var list<array{mobile: string, text: string}> */
    private array $sms = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jdy2_sms_auth.login_enabled' => true,
            'jdy2_sms_auth.reset_enabled' => false,
            'jdy2_sms_auth.register_enabled' => true,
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
            'jdy2_billing.enabled' => false,
            'services.internal.token' => '',
        ]);
        $this->sms = [];
        Http::fake(function (ClientRequest $r) {
            if (str_contains($r->url(), 'sms.test')) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $this->sms[] = ['mobile' => (string) ($q['m'] ?? ''), 'text' => (string) ($q['c'] ?? '')];

                return Http::response('0', 200);
            }

            return Http::response(['ok' => true], 200);
        });
    }

    public function test_switch_and_options(): void
    {
        $this->getJson('/api/v1/auth/sms/options')->assertOk()->assertJson(['sms_register' => true]);
        config(['jdy2_sms_auth.register_enabled' => false]);
        $this->getJson('/api/v1/auth/sms/options')->assertOk()->assertJson(['sms_register' => false]);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'register'])
            ->assertStatus(403)->assertJsonPath('code', 'SMS_FEATURE_DISABLED')->assertJsonPath('message', '自助注册即将开放，敬请期待');
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => '123456', 'password' => 'abc123'])
            ->assertStatus(403)->assertJsonPath('code', 'SMS_FEATURE_DISABLED');
        $this->assertSame(0, User::query()->count());
    }

    public function test_config_follows_register_mode(): void
    {
        $read = static function (?string $v): bool {
            $v === null ? putenv('JDY2_REGISTER_MODE') : putenv('JDY2_REGISTER_MODE='.$v);
            unset($_ENV['JDY2_REGISTER_MODE'], $_SERVER['JDY2_REGISTER_MODE']);
            if ($v !== null) {
                $_ENV['JDY2_REGISTER_MODE'] = $_SERVER['JDY2_REGISTER_MODE'] = $v;
            }
            try {
                return (bool) (require base_path('config/jdy2_sms_auth.php'))['register_enabled'];
            } finally {
                putenv('JDY2_REGISTER_MODE');
                unset($_ENV['JDY2_REGISTER_MODE'], $_SERVER['JDY2_REGISTER_MODE']);
            }
        };
        $this->assertFalse($read(null));
        $this->assertFalse($read('closed'));
        $this->assertFalse($read('on'));
        $this->assertTrue($read('invite_only'));
        $this->assertTrue($read('OPEN'));
    }

    public function test_full_register_flow(): void
    {
        $code = $this->sendCode(self::MOBILE);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $res = $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'abc_123']);
        $res->assertStatus(201)->assertJsonPath('mobile', self::MOBILE)->assertJsonPath('username', self::MOBILE);
        $user = User::query()->findOrFail((int) $res->json('user_id'));
        $this->assertTrue(Hash::check('abc_123', $user->password));
        $this->assertSame(self::MOBILE.'@register.newcube.local', $user->email);

        // 注册后能用密码拿建企前会话（H5 的「自动登录」就是这一步）
        $this->postJson('/api/v1/auth/prelogin-session', ['username' => self::MOBILE, 'password' => 'abc_123', 'client' => 'h5'])
            ->assertOk()->assertJsonStructure(['token']);

        // 验证码一次性
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'abc_123'])
            ->assertStatus(422);
        $events = DB::table('jdy2_sms_auth_logs')->orderBy('id')->get()->map(fn ($r) => $r->event.':'.$r->result)->all();
        $this->assertContains('register:created', $events);
    }

    public function test_registered_mobile_is_ghost_with_identical_response(): void
    {
        User::factory()->create(['username' => 'old', 'mobile' => self::REGISTERED, 'password' => 'secret123']);
        $a = $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::MOBILE, 'scene' => 'register'])->assertOk();
        $b = $this->postJson('/api/v1/auth/sms/code', ['mobile' => self::REGISTERED, 'scene' => 'register'])->assertOk();
        $this->assertSame($a->json(), $b->json());
        $this->assertSame('如该手机号未注册，将收到短信验证码；已注册的手机号请直接登录', $a->json('message'));
        $this->assertCount(1, $this->sms, '已注册的号码不发注册验证码');
        $this->assertSame(self::MOBILE, $this->sms[0]['mobile']);

        // 已注册的号码怎么猜都验不过，表现是验证码错误
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::REGISTERED, 'code' => '123456', 'password' => 'abc123'])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');
        $this->assertSame(1, User::query()->where('mobile', self::REGISTERED)->count());
    }

    public function test_scene_isolation_and_fixed_code_ignored(): void
    {
        User::factory()->create(['username' => 'old', 'mobile' => self::REGISTERED, 'password' => 'secret123']);
        $loginCode = $this->sendCode(self::REGISTERED, 'login');
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::REGISTERED, 'code' => $loginCode, 'password' => 'abc123'])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');

        config(['sms.fixed_code' => '111111']);
        $this->sendCode(self::MOBILE);
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => '111111', 'password' => 'abc123'])
            ->assertStatus(422);
        $this->assertSame(0, User::query()->where('mobile', self::MOBILE)->count());
    }

    public function test_wrong_code_five_times_burns_code(): void
    {
        $code = $this->sendCode(self::MOBILE);
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $wrong, 'password' => 'abc123'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $wrong, 'password' => 'abc123'])
            ->assertStatus(429)->assertJsonPath('code', 'SMS_CODE_ATTEMPTS_EXCEEDED');
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'abc123'])->assertStatus(422);
        $this->assertSame(0, User::query()->count());
    }

    public function test_username_taken_does_not_consume_code(): void
    {
        User::factory()->create(['username' => 'taken', 'mobile' => self::REGISTERED, 'password' => 'secret123']);
        $code = $this->sendCode(self::MOBILE);
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'abc123', 'username' => 'taken'])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_USERNAME_TAKEN');
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'abc123', 'username' => 'fresh_one'])
            ->assertStatus(201)->assertJsonPath('username', 'fresh_one');
    }

    public function test_mobile_registered_between_code_and_submit(): void
    {
        $code = $this->sendCode(self::MOBILE);
        User::factory()->create(['username' => 'racer', 'mobile' => self::MOBILE, 'password' => 'secret123']);
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'abc123'])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_MOBILE_REGISTERED');
        $this->assertSame(1, User::query()->where('mobile', self::MOBILE)->count());
    }

    public function test_validation(): void
    {
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => '123', 'code' => '123456', 'password' => 'abc123'])->assertStatus(422);
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => '12345', 'password' => 'abc123'])->assertStatus(422);
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => '123456', 'password' => 'a b'])->assertStatus(422);
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => '123456', 'password' => 'abc123', 'username' => 'x'])->assertStatus(422);
        $this->assertSame(0, User::query()->count());
    }

    private function sendCode(string $mobile, string $scene = 'register'): string
    {
        $before = count($this->sms);
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => $mobile, 'scene' => $scene])->assertOk();
        $this->assertSame($before + 1, count($this->sms), '应当发出一条短信');
        $text = $this->sms[count($this->sms) - 1]['text'];
        $this->assertSame(1, preg_match('/验证码为(\d{6})/u', $text, $m), $text);
        $this->travel(61)->seconds(); // 冷却

        return $m[1];
    }

    /** RP R-15：用户名缺省 = 手机号时，验码前不查「用户名占用」，回包与普通错码一致，不能拿来探测号码 */
    public function test_default_username_does_not_leak_registered_mobile_before_code_check(): void
    {
        User::factory()->create(['username' => self::MOBILE, 'mobile' => self::REGISTERED, 'password' => 'secret123']);
        $code = $this->sendCode(self::MOBILE);
        $wrong = $code === '000000' ? '000001' : '000000';
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $wrong, 'password' => 'abc123'])
            ->assertStatus(422)->assertJsonPath('code', 'SMS_CODE_INVALID');
        // 验码通过后才说用户名被占用
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $code, 'password' => 'abc123'])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_USERNAME_TAKEN');
        // 自填手机号格式的用户名：直接拒
        $this->postJson('/api/v1/auth/sms/register', ['mobile' => self::MOBILE, 'code' => $wrong, 'password' => 'abc123', 'username' => self::REGISTERED])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_USERNAME_INVALID');
    }
}
