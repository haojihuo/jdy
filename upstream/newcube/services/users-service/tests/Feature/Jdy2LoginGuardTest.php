<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** XG（RT1 发现）：猜密码要挡住，但不能用输错密码把别人锁在门外 */
class Jdy2LoginGuardTest extends TestCase
{
    use RefreshDatabase;

    private const M = '13800000999';

    private const ADMIN = '13800000998';

    private const DEV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const PATH = '/api/v1/auth/prelogin-session';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['jdy2.login_max_failures' => 4, 'jdy2.login_account_limits' => [[3600, 12], [86400, 20]], 'jdy2.login_strict_max_failures' => 2,
            'jdy2.login_strict_account_max' => 6, 'jdy2_sms_auth.login_enabled' => true, 'jdy2_sms_auth.reset_enabled' => true, 'services.internal.token' => '']);
        foreach ([self::M => 2, self::ADMIN => 1] as $m => $company) {
            $u = User::query()->forceCreate(['name' => 'u', 'username' => 'u'.$m, 'mobile' => $m, 'email' => $m.'@t.local', 'password' => Hash::make('right-pass'), 'status' => 1, 'must_change_password' => false]);
            DB::table('user_companies')->insert(['user_id' => $u->id, 'company_id' => $company, 'member_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function login(string $ip, string $password = 'wrong', string $user = self::M, ?string $dev = null): TestResponse
    {
        return $this->withHeaders(['X-Jdy2-Client-Ip' => $ip, 'X-Jdy2-Device' => $dev ?? ''])->postJson(self::PATH, ['username' => $user, 'password' => $password]);
    }

    /** 攻击者从一个地址输错到被锁，本人在别的网络照常登录 */
    public function test_a_stranger_cannot_lock_the_owner_out(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login('203.0.113.5')->assertStatus(422);
        }
        $this->login('203.0.113.5', 'right-pass')->assertStatus(429);
        $this->login('198.51.100.7', 'right-pass')->assertOk();
    }

    /** 攻击者和本人在同一个办公室：本人登录过的设备不受连累 */
    public function test_a_colleague_behind_the_same_ip_cannot_lock_a_known_device(): void
    {
        $this->login('203.0.113.5', 'right-pass', self::M, self::DEV)->assertOk();
        // 同一办公室的人（同网段、没有本人的设备）拼命输错，把这个网络的额度灌满
        for ($i = 0; $i < 16; $i++) {
            $this->login('203.0.113.9');
        }
        $this->login('203.0.113.9', 'right-pass')->assertStatus(429);
        // 本人带着自己的设备照常登录，不受同网络那些输错连累（这是硬保证）
        $this->login('203.0.113.5', 'right-pass', self::M, self::DEV)->assertOk();
        $this->login('203.0.113.20', 'right-pass', self::M, self::DEV)->assertOk();
    }

    /** 换很多地址猜：总量到了就停，哪怕猜中；本人的网络和设备不受影响 */
    public function test_guessing_from_many_addresses_stops(): void
    {
        $this->login('198.51.100.7', 'right-pass', self::M, self::DEV)->assertOk();
        $tried = 0;
        for ($i = 1; $i <= 30; $i++) {
            $tried += $this->login("10.0.$i.1")->getStatusCode() === 422 ? 1 : 0;
        }
        $this->assertSame(12, $tried);
        $this->login('10.9.9.9', 'right-pass')->assertStatus(429);
        $this->login('198.51.100.99', 'right-pass')->assertOk();            // 同一网段
        $this->login('10.8.8.8', 'right-pass', self::M, self::DEV)->assertOk(); // 同一台设备换了网络
    }

    /** 认得的设备也不是随便猜：额度宽很多，但不是无限 */
    public function test_a_known_device_still_has_a_limit(): void
    {
        $this->login('198.51.100.7', 'right-pass', self::M, self::DEV)->assertOk();
        $seq = [];
        for ($i = 0; $i < 60; $i++) {
            $seq[] = $this->login("10.0.$i.1", 'wrong', self::M, self::DEV)->getStatusCode();
        }
        $this->assertContains(429, $seq, 'device never locked: '.implode(',', $seq));
        $this->assertSame(422, $seq[0]);
        // 设备撑到第 12 次（3 倍）；换成陌生来源，第 5 次就被挡
        $strangerLockedAt = array_search(429, array_map(fn ($n) => $this->login('192.0.2.5')->getStatusCode(), range(1, 6)), true);
        $this->assertSame(4, $strangerLockedAt);
    }

    /** 提示说清怎么办；手机号注册没注册，次数和提示完全一样 */
    public function test_messages_do_not_tell_whether_the_account_exists(): void
    {
        $seen = [];
        foreach ([self::M, '13800000111', self::ADMIN] as $n => $user) {
            for ($i = 0; $i < 6; $i++) {
                $r = $this->login("203.0.113.$n", 'wrong', $user);
                $seen[$user][] = [$r->getStatusCode(), $r->json('code'), $r->json('message'), $r->json('errors')];
            }
        }
        $this->assertSame($seen[self::M], $seen['13800000111']);
        $this->assertSame($seen[self::M][4], $seen[self::ADMIN][4]); // 锁住以后，平台账号的提示也一样
        $this->assertSame(429, $seen[self::M][4][0]);
        $this->assertStringContainsString('用短信登录', $seen[self::M][4][2]);
        $this->assertStringContainsString('忘记密码', $seen[self::M][4][2]);
        config(['jdy2_sms_auth.login_enabled' => false, 'jdy2_sms_auth.reset_enabled' => false]);
        $this->assertStringNotContainsString('短信', (string) $this->login('203.0.113.0')->json('message'));
    }

    /** 平台账号更严，但到点自动解除；锁着时密码对不对回的一样，再试不会延长 */
    public function test_platform_accounts_lock_for_one_window_only(): void
    {
        foreach ([1, 2] as $i) {
            $this->login('203.0.113.5', 'wrong', self::ADMIN)->assertStatus(422);
        }
        $right = $this->login('203.0.113.5', 'right-pass', self::ADMIN)->assertStatus(429)->json();
        $this->assertSame($right, $this->login('203.0.113.5', 'wrong', self::ADMIN)->assertStatus(429)->json());
        $this->assertStringContainsString('请过 15 分钟再试，或用短信登录', $right['message']);
        $this->travel(10)->minutes();
        $this->login('203.0.113.5', 'wrong', self::ADMIN)->assertStatus(429); // 锁着时再试
        $this->travel(5)->minutes();
        $this->travel(5)->seconds();
        $this->login('203.0.113.5', 'right-pass', self::ADMIN)->assertOk();
    }

    /** 外人换着地址猜一整天：本人的设备、本人用过的 IP 一直能进；新设备每个窗口都会重新开放，不会一锁一天 */
    public function test_nobody_can_keep_a_platform_member_out(): void
    {
        $this->login('198.51.100.7', 'right-pass', self::ADMIN, self::DEV)->assertOk();
        $guesses = 0;
        for ($w = 0; $w < 8; $w++) {
            $this->login("192.0.2.$w", 'right-pass', self::ADMIN)->assertOk();                 // 窗口一到，新设备新网络也能进
            for ($i = 1; $i <= 10; $i++) {
                $guesses += $this->login("10.$w.$i.1", 'wrong', self::ADMIN)->getStatusCode() === 422 ? 1 : 0;
            }
            $this->login("10.$w.99.1", 'right-pass', self::ADMIN)->assertStatus(429);          // 猜中也进不来
            $this->login("10.$w.99.1", 'right-pass', self::ADMIN, self::DEV)->assertOk();     // 本人的设备
            $this->login('198.51.100.7', 'right-pass', self::ADMIN)->assertOk();               // 本人用过的 IP，换了设备
            $this->login('198.51.100.8', 'right-pass', self::ADMIN)->assertStatus(429);        // 只是同网段，不算
            $this->travel(15)->minutes();
            $this->travel(5)->seconds();
        }
        $this->assertSame(48, $guesses); // 每个窗口 6 次
        for ($i = 1; $i <= 10; $i++) {
            $this->login("10.50.$i.1", 'wrong', self::ADMIN);
        }
        $this->artisan('jdy2:login-unlock', ['mobile' => self::ADMIN, '--ip' => '10.0.9.2'])->assertSuccessful();
        $this->login('10.0.9.2', 'right-pass', self::ADMIN)->assertOk();
    }

    /** 知道本人在哪个网络的人，在那个网络里灌满次数，也只锁一个窗口，锁不到本人的设备 */
    public function test_platform_member_on_a_shared_network(): void
    {
        $this->login('198.51.100.7', 'right-pass', self::ADMIN, self::DEV)->assertOk();
        for ($i = 0; $i < 4; $i++) {
            $this->login('198.51.100.7', 'wrong', self::ADMIN)->assertStatus(422);
        }
        $this->login('198.51.100.7', 'right-pass', self::ADMIN)->assertStatus(429);
        $this->login('198.51.100.7', 'right-pass', self::ADMIN, self::DEV)->assertOk();
        $this->travel(16)->minutes();
        $this->login('198.51.100.7', 'right-pass', self::ADMIN)->assertOk();
    }

    /** 忘记密码：改完密码马上能登录，不用等 */
    public function test_a_password_reset_starts_over(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('203.0.113.5');
        }
        User::query()->where('mobile', self::M)->first()->forceFill(['password' => Hash::make('new-pass')])->save();
        $this->login('203.0.113.5', 'new-pass')->assertOk();
    }

    /** 短信验证码通过、短信找回密码成功，都让本人以后在这个来源照常用密码（不受输错锁影响） */
    public function test_sms_marks_the_source_as_trusted(): void
    {
        $id = (int) User::query()->where('mobile', self::M)->value('id');
        foreach (['user_id', 'revoked_user_id'] as $key) {
            Cache::flush();
            for ($i = 0; $i < 5; $i++) {
                $this->login('203.0.113.5');
            }
            $this->login('203.0.113.5', 'right-pass')->assertStatus(429);
            // 模拟网关转发短信第一步 / 找回密码成功后的回包，走 users 的 Jdy2IdentityGuard
            $path = $key === 'user_id' ? '/api/v1/auth/sms/companies' : '/api/v1/auth/sms/reset-password';
            \App\Support\Jdy2\LoginGuard::trustAfterSms(
                \Illuminate\Http\Request::create($path, 'POST', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_JDY2_CLIENT_IP' => '203.0.113.5']),
                new \Illuminate\Http\JsonResponse([$key => $id], 200),
            );
            $this->login('203.0.113.5', 'right-pass')->assertOk();
        }
    }

    /** 没验到密码的失败不占名额；成功一次，输错的次数清零 */
    public function test_only_wrong_passwords_count(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->withHeaders(['X-Jdy2-Client-Ip' => '203.0.113.5'])->postJson('/api/v1/auth/login', ['username' => self::M, 'password' => 'right-pass']);
        }
        for ($round = 0; $round < 3; $round++) {
            $this->login('203.0.113.5')->assertStatus(422);
            $this->login('203.0.113.5')->assertStatus(422);
            $this->login('203.0.113.5', 'right-pass')->assertOk();
        }
    }

    /** 还是初始密码的账号登录成功，不算认得这台设备 */
    public function test_initial_password_login_is_not_trusted(): void
    {
        User::query()->where('mobile', self::M)->update(['must_change_password' => true]);
        $this->login('203.0.113.5', 'right-pass', self::M, self::DEV)->assertOk();
        for ($i = 1; $i <= 12; $i++) {
            $this->login("10.0.$i.1");
        }
        $this->login('203.0.113.5', 'right-pass', self::M, self::DEV)->assertStatus(429);
    }

    /** @return array<string, array{0: string}> */
    public static function spellings(): array
    {
        $map = static fn (int $zero): string => implode('', array_map(static fn (string $d): string => mb_chr($zero + (int) $d), str_split(self::M)));

        return ['全角' => [$map(0xFF10)], '阿拉伯数字' => [$map(0x0660)], '天城文数字' => [$map(0x0966)], '数学粗体' => [$map(0x1D7CE)], '中间夹零宽' => ["138\u{200B}00000999"], '带重音符' => ["1\u{0301}3800000999"], '半全混写' => ["1\u{FF13}800000999"]];
    }

    /**
     * 全角等写法绕不过计数：密码登录和公众号绑定两个入口都只认 11 位半角数字，正确密码也进不去，所以试不出密码。
     * 万一以后哪个入口放宽了，计数也会把它们算成同一个账号。首尾空白这类能登录的写法见 Jdy2LoginLockTest。
     */
    #[DataProvider('spellings')]
    public function test_other_spellings_cannot_guess_a_password(string $spelling): void
    {
        $wrong = $this->login('203.0.113.5', 'wrong', $spelling)->assertStatus(422)->json();
        $this->assertSame($wrong, $this->login('203.0.113.5', 'right-pass', $spelling)->assertStatus(422)->json());
        $prefix = (new \ReflectionClass(\App\Domain\Auth\WechatOaLoginService::class))->getConstant('BIND_TICKET_CACHE_PREFIX');
        $bodies = [];
        foreach (['wrong', 'right-pass'] as $password) {
            Cache::put($prefix.'T', ['openid' => 'o', 'company_id' => 2, 'expires_at' => time() + 300], 300);
            $bodies[] = $this->postJson('/api/v1/auth/wechat/oa-bindlogin', ['company_id' => 2, 'bind_ticket' => 'T', 'mobile' => $spelling, 'password' => $password])->assertStatus(422)->json();
        }
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertSame(self::M, \App\Support\Jdy2\LoginGuard::canonical($spelling));
    }

    /**
     * RT3：同一个浏览器（认得的设备）连错 34 次没被锁。设备上限定为 3 倍（这里 4×3=12 次），第 13 次挡住；
     * 认得的网络、没带设备的是 2 倍（8 次）。挡住以后正确密码也进不去，换设备或短信。
     */
    public function test_a_known_device_is_stopped_at_three_times_the_limit(): void
    {
        $this->login('198.51.100.7', 'right-pass', self::M, self::DEV)->assertOk();
        for ($i = 0; $i < 12; $i++) {
            $this->login('198.51.100.7', 'wrong', self::M, self::DEV)->assertStatus(422);
        }
        $this->login('198.51.100.7', 'right-pass', self::M, self::DEV)->assertStatus(429);
        // 同网段、没带这台设备的人另算，2 倍
        for ($i = 0; $i < 8; $i++) {
            $this->login('198.51.100.8')->assertStatus(422);
        }
        $this->login('198.51.100.8', 'right-pass')->assertStatus(429);
    }

    /**
     * RT3：users 服务看不到真实来源（没经过网关、或内部令牌不对）时，人人都是 127.0.0.1。
     * 本人在这里登录过一次，不能让所有人都变成「认得的网络」。
     */
    public function test_loopback_is_never_a_known_network(): void
    {
        config(['services.internal.token' => 'internal-token']);
        $this->login('203.0.113.5', 'right-pass', self::M, self::DEV)->assertOk(); // 头不被信任，按 127.0.0.1 算
        for ($i = 0; $i < 4; $i++) {
            $this->login('198.51.100.66')->assertStatus(422);
        }
        $this->login('198.51.100.66', 'right-pass')->assertStatus(429);
        // 本人带登录过的设备仍然照常
        $this->login('203.0.113.5', 'right-pass', self::M, self::DEV)->assertOk();
    }
}
