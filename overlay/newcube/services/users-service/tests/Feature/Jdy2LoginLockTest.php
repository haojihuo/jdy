<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * jdy2 overlay（P4）：换一种写法写同一个手机号，不能绕过「输错多次锁定」。
 * 框架会在进控制器前去掉首尾的全角空格、零宽字符，锁定计数比它早执行，原来只认半角空格，于是这些写法能登录却不计数。
 */
class Jdy2LoginLockTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '13800000999';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2.login_max_failures' => 3]);
        User::query()->forceCreate([
            'name' => 'lock', 'username' => 'lock', 'mobile' => self::MOBILE, 'email' => 'lock@t.local',
            'password' => Hash::make('right-pass'), 'status' => 1, 'must_change_password' => false,
        ]);
    }

    private function login(string $username, string $password): int
    {
        return $this->postJson('/api/v1/auth/prelogin-session', ['username' => $username, 'password' => $password])->getStatusCode();
    }

    /** @return array<string, array{0: string}> */
    public static function spellings(): array
    {
        return [
            '全角空格' => ["\u{3000}".self::MOBILE],
            '零宽空格' => [self::MOBILE."\u{200B}"],
            '字节序标记' => ["\u{FEFF}".self::MOBILE],
            '不换行空格' => [self::MOBILE."\u{00A0}"],
            '从左到右标记' => ["\u{200E}".self::MOBILE],
            '半角空格' => [' '.self::MOBILE.' '],
        ];
    }

    #[DataProvider('spellings')]
    public function test_other_spellings_share_the_same_lock(string $spelling): void
    {
        foreach ([1, 2, 3] as $ignored) {
            $this->assertSame(422, $this->login($spelling, 'wrong'));
        }
        $this->assertSame(429, $this->login($spelling, 'right-pass'));
        $this->assertSame(429, $this->login(self::MOBILE, 'right-pass'));
    }

    public function test_full_width_digits_are_not_a_login_name(): void
    {
        $full = strtr(self::MOBILE, array_combine(array_map('strval', range(0, 9)), ['０', '１', '２', '３', '４', '５', '６', '７', '８', '９']));
        $this->assertSame(422, $this->login($full, 'right-pass'));
        $this->assertSame(200, $this->login(self::MOBILE, 'right-pass'));
    }
}
