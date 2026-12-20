<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompany;
use App\Support\Jdy2\CreatorName;
use App\Support\Jdy2\PasswordPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（FD8 修复 F2）：弱口令、企业名称上限、开通失败回滚、管理员重置成员密码、创建人默认姓名。
 */
class Jdy2F2AccountTest extends TestCase
{
    use RefreshDatabase;

    private const RESET = '/api/v1/internal/jdy2/member-password-reset';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'itok']);
    }

    // ---- 密码强度（E10 P1-5）----

    public function test_password_policy_rejects_weak_and_accepts_reasonable(): void
    {
        foreach (['123456', '12345678', 'abcdef', 'abc123', 'ABC123', 'password', 'Password1', 'a123456', 'qwerty123', 'aaaaaa', '111111', '654321', 'abc', 'abc 123', 'abcdefghij1234567890'] as $weak) {
            $this->assertNotNull(PasswordPolicy::check($weak), $weak);
        }
        foreach (['Jdy2fix88', 'k7m3p9q2', 'hello_2026', 'Zx9_wq81'] as $ok) {
            $this->assertNull(PasswordPolicy::check($ok), $ok);
        }
        for ($i = 0; $i < 200; $i++) {
            $t = PasswordPolicy::temporary();
            $this->assertSame(10, strlen($t));
            $this->assertNull(PasswordPolicy::check($t), $t);
        }
    }

    public function test_forced_change_password_rejects_weak_new_password(): void
    {
        $u = User::factory()->create(['mobile' => '13800138001', 'password' => 'Temp9x7k2m', 'must_change_password' => true]);
        Sanctum::actingAs($u);
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Temp9x7k2m', 'password' => '123456'])
            ->assertStatus(422)->assertJsonPath('code', 'AUTH_PASSWORD_WEAK')->assertJsonStructure(['errors' => ['password']]);
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Temp9x7k2m', 'password' => 'abc123'])->assertStatus(422);
        $this->assertTrue((bool) $u->fresh()->must_change_password, '弱口令没被接受');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Temp9x7k2m', 'password' => 'Newpass2026'])->assertOk();
        $this->assertFalse((bool) $u->fresh()->must_change_password);
        $this->assertTrue(Hash::check('Newpass2026', $u->fresh()->password));
    }

    // ---- 建企业（E01 P1-3）----

    public function test_create_enterprise_name_longer_than_128_rejected_before_any_call(): void
    {
        Http::fake();
        $u = User::factory()->create(['mobile' => '13800138002']);
        Sanctum::actingAs($u);
        $this->postJson('/api/v1/auth/create-enterprise', ['name' => str_repeat('企', 129), 'code' => 'corp_long'])
            ->assertStatus(422)->assertJsonPath('errors.name.0', '企业名称长度不能超过 128 个字符');
        Http::assertNothingSent();
    }

    public function test_provision_failed_rolls_back_and_issues_no_token(): void
    {
        config(['services.company.base_url' => 'http://company.test', 'services.company_service.base_url' => 'http://company.test']);
        Http::fake([
            'http://company.test/api/v1/companies' => Http::response(['id' => 300, 'name' => '坏企业', 'code' => 'corp_bad', 'status' => 'active'], 201),
            'http://company.test/api/v1/companies/300/provision-db' => Http::response(['company_id' => 300, 'status' => 'failed', 'message' => 'boom'], 200),
            'http://company.test/api/v1/internal/companies/300' => Http::response(['ok' => true], 200),
        ]);
        $u = User::factory()->create(['mobile' => '13800138003']);
        Sanctum::actingAs($u);

        $r = $this->postJson('/api/v1/auth/create-enterprise', ['name' => '坏企业', 'code' => 'corp_bad'])->assertStatus(422);
        $this->assertStringContainsString('企业开通失败', (string) $r->json('errors.name.0'));
        $this->assertNull($r->json('token'));
        $this->assertFalse(UserCompany::query()->where('company_id', 300)->exists());
        $this->assertFalse(Company::query()->whereKey(300)->exists());
        Http::assertSent(fn ($req) => $req->method() === 'DELETE' && str_ends_with($req->url(), '/api/v1/internal/companies/300'));
    }

    public function test_creator_contact_defaults_to_user_name(): void
    {
        $u = new User(['name' => '张三']);
        $this->assertSame('李四', CreatorName::contact(' 李四 ', $u));
        $this->assertSame('张三', CreatorName::contact(null, $u));
        $this->assertSame('张三', CreatorName::contact('', $u));
        $this->assertNull(CreatorName::contact(null, new User(['name' => '13800138000'])));
        $this->assertNull(CreatorName::contact(null, new User(['name' => '<b>x</b>'])));
        $this->assertNull(CreatorName::contact(null, new User(['name' => ''])));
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
        $temp = (string) $r->json('temp_password');
        $this->assertNull(PasswordPolicy::check($temp));
        $fresh = $target->fresh();
        $this->assertTrue(Hash::check($temp, $fresh->password));
        $this->assertFalse(Hash::check('Oldpass2026', $fresh->password));
        $this->assertTrue((bool) $fresh->must_change_password);
        $this->assertSame(0, $fresh->tokens()->count());
    }
}
