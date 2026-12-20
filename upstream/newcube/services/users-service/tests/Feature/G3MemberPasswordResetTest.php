<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompany;
use App\Support\Jdy2\PasswordPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（G3 2026-12-19）：管理员把成员密码重置为初始密码（FD8 F2 的执行端，用户定的规矩：重置为 123456 + 强制改密）。
 */
class G3MemberPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const RESET = '/api/v1/internal/jdy2/member-password-reset';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'itok', 'auth.default_provision_password' => '123456']);
    }

    // ---- 管理员重置成员密码（E01 P1-2 / E10）----

    private function member(int $uid, int $cid, bool $owner = false, string $status = 'active'): void
    {
        UserCompany::query()->create([
            'user_id' => $uid, 'company_id' => $cid, 'member_status' => $status, 'is_owner' => $owner,
            'permission_level' => $owner ? 'super_admin' : 'employee', 'joined_at' => now(),
        ]);
    }

    public function test_member_password_reset_rules_and_effect(): void
    {
        $op = User::factory()->create(['mobile' => '13800138010']);
        $target = User::factory()->create(['mobile' => '13800138011', 'password' => 'Oldpass2026']);
        $multi = User::factory()->create(['mobile' => '13800138012']);
        $owner = User::factory()->create(['mobile' => '13800138013']);
        $this->member($op->id, 7, true);
        $this->member($target->id, 7);
        $this->member($multi->id, 7);
        $this->member($multi->id, 8, false, 'frozen');
        $this->member($owner->id, 7);
        $this->member($owner->id, 9, true);
        $target->createToken('web');
        $target->createToken('h5');
        $h = ['X-Internal-Service-Token' => 'itok'];
        $body = fn (int $uid, int $cid = 7) => ['user_id' => $uid, 'company_id' => $cid, 'operator_user_id' => $op->id];

        // 口令：缺 / 错 → 403（不论全局开关）；没配置 → 503
        $this->postJson(self::RESET, $body($target->id))->assertStatus(403);
        $this->postJson(self::RESET, $body($target->id), ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        config(['services.internal.token' => '']);
        $this->postJson(self::RESET, $body($target->id), $h)->assertStatus(503);
        config(['services.internal.token' => 'itok']);

        $this->postJson(self::RESET, ['user_id' => $op->id, 'company_id' => 7, 'operator_user_id' => $op->id], $h)->assertStatus(409)->assertJsonPath('code', 'SELF_FORBIDDEN');
        $this->postJson(self::RESET, $body($target->id, 8), $h)->assertStatus(404)->assertJsonPath('code', 'MEMBER_NOT_FOUND');
        $this->postJson(self::RESET, $body(999999), $h)->assertStatus(404);
        $this->postJson(self::RESET, $body($owner->id), $h)->assertStatus(403)->assertJsonPath('code', 'OWNER_PASSWORD_SELF_ONLY');
        $this->postJson(self::RESET, $body($multi->id), $h)->assertStatus(409)->assertJsonPath('code', 'MEMBER_HAS_OTHER_COMPANIES');

        $r = $this->postJson(self::RESET, $body($target->id), $h)->assertOk()
            ->assertJsonPath('must_change_password', true)->assertJsonPath('tokens_revoked', 2)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('123456', $r->json('initial_password'));
        $fresh = $target->fresh();
        $this->assertTrue(Hash::check('123456', $fresh->password));
        $this->assertFalse(Hash::check('Oldpass2026', $fresh->password));
        $this->assertTrue((bool) $fresh->must_change_password);
        $this->assertSame(0, $fresh->tokens()->count());
    }

    public function test_reset_refused_when_initial_password_not_configured(): void
    {
        $op = User::factory()->create(['mobile' => '13800138020']);
        $target = User::factory()->create(['mobile' => '13800138021', 'password' => 'Oldpass2026']);
        $this->member($op->id, 7, true);
        $this->member($target->id, 7);
        config(['auth.default_provision_password' => '']);
        $this->postJson(self::RESET, ['user_id' => $target->id, 'company_id' => 7, 'operator_user_id' => $op->id], ['X-Internal-Service-Token' => 'itok'])
            ->assertStatus(503)->assertJsonPath('code', 'RESET_UNAVAILABLE');
        $this->assertTrue(Hash::check('Oldpass2026', $target->fresh()->password));
    }
}
