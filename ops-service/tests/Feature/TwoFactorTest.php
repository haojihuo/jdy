<?php

namespace Tests\Feature;

use App\TwoFactor\Totp;
use App\TwoFactor\VerifyToken;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    public function test_setup_enable_verify_disable_flow(): void
    {
        $sid = $this->makeStaff(10, ['readonly']);
        $h = $this->gw(10);

        $this->postJson('/api/v1/ops/2fa/verify', ['code' => '123456'], $h)->assertStatus(409)->assertJsonPath('code', 'OPS_2FA_NOT_ENABLED')
            ->assertJsonPath('data.totp_enabled', false);
        $this->postJson('/api/v1/ops/2fa/enable', ['code' => '123456'], $h)->assertStatus(409)->assertJsonPath('code', 'OPS_2FA_NOT_SETUP');

        $r = $this->postJson('/api/v1/ops/2fa/setup', [], $h)->assertOk();
        $secret = $r->json('data.secret');
        $this->assertStringStartsWith('otpauth://totp/', $r->json('data.otpauth_uri'));
        $this->assertStringNotContainsString($secret, (string) DB::table('ops_staff')->where('id', $sid)->value('totp_pending_secret'), '密钥加密存');

        $this->postJson('/api/v1/ops/2fa/enable', ['code' => 'abc'], $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->postJson('/api/v1/ops/2fa/enable', ['code' => Totp::code($secret, Totp::step())], $h)->assertOk();
        $this->getJson('/api/v1/ops/me', $h)->assertJsonPath('data.totp_enabled', true);
        $this->postJson('/api/v1/ops/2fa/setup', [], $h)->assertStatus(409)->assertJsonPath('code', 'OPS_2FA_ALREADY_ENABLED');

        // 同一步的码已用于开启 → 不能再换凭证；下一步的可以
        $this->postJson('/api/v1/ops/2fa/verify', ['code' => Totp::code($secret, Totp::step())], $h)->assertStatus(422)->assertJsonPath('code', 'OPS_2FA_INVALID');
        $v = $this->postJson('/api/v1/ops/2fa/verify', ['code' => Totp::code($secret, Totp::step() + 1)], $h)->assertOk();
        $this->assertSame(300, $v->json('data.ttl'));
        $tok = VerifyToken::verify('test-ops-verify-secret', $v->json('data.verify_token'), 10);
        $this->assertSame($sid, $tok['sid']);

        $this->postJson('/api/v1/ops/2fa/disable', ['code' => Totp::code($secret, Totp::step() - 1)], $h)->assertStatus(422);
        $this->assertSame(1, (int) DB::table('ops_staff')->where('id', $sid)->value('totp_fail_count'), '错误计数提交了（没随异常回滚）');
        $this->postJson('/api/v1/ops/2fa/disable', ['code' => Totp::code($secret, Totp::step() + 1)], $h)->assertStatus(422); // 凭证用过的那一步也不能再用
    }

    public function test_lockout_after_five_failures(): void
    {
        $this->makeStaff(11, ['readonly'], 'active', true);
        $h = $this->gw(11);
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/ops/2fa/verify', ['code' => '000000'], $h)->assertStatus(422)->assertJsonPath('data.remaining', 4 - $i);
        }
        $this->postJson('/api/v1/ops/2fa/verify', ['code' => '000000'], $h)->assertStatus(422);
        // 第 6 次（即使码对）也被锁
        $this->postJson('/api/v1/ops/2fa/verify', ['code' => $this->totpNow(11)], $h)->assertStatus(429)->assertJsonPath('code', 'OPS_2FA_LOCKED');
        $this->travel(16)->minutes();
        $this->postJson('/api/v1/ops/2fa/verify', ['code' => $this->totpNow(11)], $h)->assertOk();
    }

    public function test_non_staff_and_disabled_cannot_use_2fa(): void
    {
        $this->postJson('/api/v1/ops/2fa/setup', [], $this->gw(12))->assertStatus(403)->assertJsonPath('code', 'OPS_NOT_STAFF');
        $this->makeStaff(13, ['readonly'], 'disabled', true);
        $this->postJson('/api/v1/ops/2fa/verify', ['code' => $this->totpNow(13)], $this->gw(13))->assertStatus(403)->assertJsonPath('code', 'OPS_STAFF_DISABLED');
    }

    public function test_internal_2fa_check(): void
    {
        $sid = $this->makeStaff(14, ['readonly'], 'active', true);
        $tok = $this->stepUp(14)['X-Ops-Verify-Token'];
        $h = ['X-Ops-Internal-Token' => 'test-ops-internal', 'Accept' => 'application/json'];
        $this->postJson('/api/v1/internal/ops/2fa/check', ['token' => $tok, 'user_id' => 14], $h)->assertOk()
            ->assertJsonPath('data.valid', true)->assertJsonPath('data.staff_id', $sid);
        $this->postJson('/api/v1/internal/ops/2fa/check', ['token' => $tok, 'user_id' => 15], $h)->assertJsonPath('data.valid', false);
        $this->postJson('/api/v1/internal/ops/2fa/check', ['token' => $tok, 'user_id' => 14], ['X-Ops-Internal-Token' => 'test-ops-gateway'])->assertStatus(403);
        DB::table('ops_staff')->where('id', $sid)->update(['status' => 'disabled']);
        $this->postJson('/api/v1/internal/ops/2fa/check', ['token' => $tok, 'user_id' => 14], $h)->assertJsonPath('data.valid', false);
    }
}
