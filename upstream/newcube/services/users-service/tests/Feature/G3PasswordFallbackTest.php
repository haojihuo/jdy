<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（G3 2026-12-19，账号自助）：短信通道没开时，已登录的人用「旧密码 + 新密码」改密码；
 * 短信开了以后保持上游要求（平时改密要短信）；旧密码 15 分钟内最多错 5 次。
 */
class G3PasswordFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/auth/change-password';

    private function user(): array
    {
        $u = User::factory()->create(['mobile' => '13800138600', 'password' => 'Oldpass2026', 'must_change_password' => false]);
        RateLimiter::clear('jdy2:pwd-current:'.$u->id);

        return [$u, ['Authorization' => 'Bearer '.$u->createToken('auth')->plainTextToken]];
    }

    public function test_without_sms_the_current_password_is_enough(): void
    {
        config(['sms.driver' => 'log', 'jdy2_sms_auth.allow_log_channel' => false]);
        [$u, $h] = $this->user();
        $this->postJson(self::URL, ['current_password' => 'Oldpass2026', 'password' => 'Newpass2026'], $h)->assertOk();
        $u->refresh();
        $this->assertTrue(Hash::check('Newpass2026', $u->password));
        $this->assertFalse((bool) $u->must_change_password);
    }

    public function test_with_sms_ready_the_old_rule_stays(): void
    {
        config(['sms.driver' => 'smsbao', 'sms.smsbao.user' => 'u', 'sms.smsbao.password' => 'p']);
        [$u, $h] = $this->user();
        $this->postJson(self::URL, ['current_password' => 'Oldpass2026', 'password' => 'Newpass2026'], $h)
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_PASSWORD_SMS_REQUIRED');
        $this->assertTrue(Hash::check('Oldpass2026', $u->refresh()->password));
    }

    public function test_wrong_current_password_is_limited_to_five_tries(): void
    {
        config(['sms.driver' => 'log', 'jdy2_sms_auth.allow_log_channel' => false]);
        [$u, $h] = $this->user();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::URL, ['current_password' => 'Wrongpass1', 'password' => 'Newpass2026'], $h)->assertStatus(422);
        }
        // 第 6 次就算原密码对了也先挡住
        $r = $this->postJson(self::URL, ['current_password' => 'Oldpass2026', 'password' => 'Newpass2026'], $h)->assertStatus(422);
        $this->assertStringContainsString('次数太多', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        $this->assertTrue(Hash::check('Oldpass2026', $u->refresh()->password));
    }
}
