<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（合作伙伴 F 包）：委托身份（授权、换取、鉴权复查、吊销、账号级接口）。
 */
class Jdy2DelegationTokenTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 100;

    private const PARTNER_CO = 200;

    private const OTHER = 300;

    private const DLG = 77;

    private const ITOK = 'test-internal-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.internal.token' => self::ITOK,
            'services.company.url' => 'http://company.test',
            'jdy2.gateway_url' => '',
            'jdy2_delegation.partner_url' => 'http://partner.test',
            'jdy2_delegation.partner_internal_token' => 'ptok',
        ]);
        Http::fake([
            'http://company.test/api/v1/internal/companies/*/summary' => Http::response(['id' => self::CUSTOMER, 'name' => '客户企业', 'status' => 'active']),
            'http://company.test/*' => Http::response(['message' => 'missing'], 404),
            'http://partner.test/*' => Http::response(['code' => 'OK']),
        ]);
    }

    // ---------- helpers ----------

    private function partner(string $mobile = '13900000001'): User
    {
        $user = User::factory()->create(['mobile' => $mobile, 'password' => 'secret123', 'status' => AuthConstants::USER_ACCOUNT_NORMAL]);
        UserCompany::query()->create([
            'user_id' => $user->id, 'company_id' => self::PARTNER_CO, 'member_status' => AuthConstants::MEMBERSHIP_ACTIVE, 'is_owner' => false,
        ]);

        return $user;
    }

    private function normalToken(User $user, int $companyId = self::PARTNER_CO): string
    {
        $t = $user->createToken('pc', ['*'], now()->addDays(30));
        $t->accessToken->company_id = $companyId;
        $t->accessToken->save();

        return $t->plainTextToken;
    }

    /** @param list<int> $userIds */
    private function grant(array $userIds, string $status = 'active', string $kind = 'production', int $company = self::CUSTOMER, ?string $expires = null)
    {
        return $this->withHeaders(['X-Internal-Service-Token' => self::ITOK])->putJson('/api/v1/internal/jdy2/delegate/grants', [
            'delegation_id' => self::DLG,
            'delegation_no' => 'DLG-77',
            'company_id' => $company,
            'target_kind' => $kind,
            'status' => $status,
            'expires_at' => $expires ?? now()->addDays(3)->toIso8601String(),
            'partner_subject_id' => 9,
            'partner_name' => '好伙伴',
            'scope_version' => 1,
            'items' => array_map(static fn (int $id) => ['user_id' => $id, 'role' => 'data_operator'], $userIds),
        ]);
    }

    private function code(User $user, string $kind = 'production', int $ttl = 60): string
    {
        $plain = bin2hex(random_bytes(16));
        $this->withHeaders(['X-Internal-Service-Token' => self::ITOK])->postJson('/api/v1/internal/jdy2/delegate/issue-token', [
            'delegation_id' => self::DLG, 'user_id' => $user->id, 'target_kind' => $kind,
            'code_hash' => hash('sha256', $plain), 'ttl_seconds' => $ttl,
        ])->assertOk();

        return $plain;
    }

    private function req(string $method, string $uri, string $bearer, array $body = [])
    {
        // 测试里同一个应用实例处理多个请求：清掉守卫缓存的用户，每次都按 token 重新鉴权
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->json($method, $uri, $body, ['Authorization' => 'Bearer '.$bearer]);
    }

    private function exchange(string $normal, string $code)
    {
        return $this->req('POST', '/api/v1/auth/delegate/exchange', $normal, ['code' => $code]);
    }

    private function enter(User $user, string $normal, string $kind = 'production'): string
    {
        $r = $this->exchange($normal, $this->code($user, $kind));
        $r->assertOk();

        return (string) $r->json('data.token');
    }

    // ---------- tests ----------

    public function test_internal_endpoints_require_token_even_when_global_enforce_is_off(): void
    {
        config(['jdy2.internal_token_enforce' => false]);
        $this->putJson('/api/v1/internal/jdy2/delegate/grants', [])->assertStatus(403);
        $this->withHeaders(['X-Internal-Service-Token' => 'wrong'])->postJson('/api/v1/internal/jdy2/delegate/issue-token', [])->assertStatus(403);
        $this->deleteJson('/api/v1/internal/jdy2/delegate/grants/1')->assertStatus(403);
        config(['services.internal.token' => '']);
        $this->withHeaders(['X-Internal-Service-Token' => ''])->putJson('/api/v1/internal/jdy2/sandbox-companies/5')->assertStatus(403);
    }

    public function test_exchange_issues_scoped_token_and_partner_own_token_survives(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->req('GET', '/api/v1/auth/me', $normal)->assertOk()->assertJsonPath('company_id', self::PARTNER_CO);

        $this->grant([$u->id])->assertOk()->assertJsonPath('data.active.0', $u->id);
        $dlg = $this->enter($u, $normal);

        $me = $this->req('GET', '/api/v1/auth/me', $dlg)->assertOk();
        $me->assertJsonPath('company_id', self::CUSTOMER)
            ->assertJsonPath('delegate.delegation_id', self::DLG)
            ->assertJsonPath('delegate.real_user_id', $u->id)
            ->assertJsonPath('delegate.mode', 'production')
            ->assertJsonPath('delegate.target_company_id', self::CUSTOMER);

        // 伙伴本人的普通 token 没被顶掉，也没有 delegate 块
        $own = $this->req('GET', '/api/v1/auth/me', $normal)->assertOk();
        $own->assertJsonPath('company_id', self::PARTNER_CO);
        $this->assertArrayNotHasKey('delegate', $own->json());

        // 委托 token 不在 user_companies 里，普通登录选不到客户企业
        $this->assertFalse(UserCompany::query()->where('user_id', $u->id)->where('company_id', self::CUSTOMER)->exists());
        Http::assertSent(static fn ($req) => str_contains($req->url(), '/internal/partner/delegation-sessions') && $req['event'] === 'issued');
    }

    public function test_token_bound_company_cannot_be_swapped(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $normal);
        $row = PersonalAccessToken::findToken($dlg);

        foreach ([self::PARTNER_CO, self::OTHER] as $cid) {
            $row->forceFill(['company_id' => $cid])->save();
            $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();
        }
    }

    public function test_grant_for_other_company_does_not_cover_token(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $normal);
        // 授权被改到别家企业（不该发生）：旧企业上的 token 立即作废
        $this->grant([$u->id], 'active', 'production', self::OTHER)->assertOk();
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();
    }

    public function test_revoke_and_suspend_make_token_invalid(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $normal);
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertOk();

        $this->flushHeaders();
        $this->withHeaders(['X-Internal-Service-Token' => self::ITOK])
            ->deleteJson('/api/v1/internal/jdy2/delegate/grants/'.self::DLG.'?reason=terminated')
            ->assertOk()->assertJsonPath('data.tokens_revoked', 1);
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();
        $this->req('GET', '/api/v1/auth/me', $normal)->assertOk();

        // 暂停：重新授权、进入，再置 suspended
        $this->flushHeaders();
        $this->grant([$u->id])->assertOk();
        $dlg2 = $this->enter($u, $normal);
        $this->req('GET', '/api/v1/auth/me', $dlg2)->assertOk();
        $this->flushHeaders();
        $this->grant([$u->id], 'suspended')->assertOk();
        $this->req('GET', '/api/v1/auth/me', $dlg2)->assertUnauthorized();
        // 暂停期间也换不到新 token
        $this->flushHeaders();
        $this->withHeaders(['X-Internal-Service-Token' => self::ITOK])->postJson('/api/v1/internal/jdy2/delegate/issue-token', [
            'delegation_id' => self::DLG, 'user_id' => $u->id, 'target_kind' => 'production', 'code_hash' => str_repeat('a', 64),
        ])->assertNotFound();
    }

    public function test_policy_rechecks_grant_even_if_token_row_survives(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $normal);
        // 模拟「删 token 那一步失败了」：只改授权行，token 还在
        DB::table('jdy2_delegate_grants')->update(['status' => 'revoked', 'revoked_at' => now()]);
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();
    }

    public function test_unassigned_staff_lose_access(): void
    {
        $a = $this->partner('13900000001');
        $b = $this->partner('13900000002');
        $this->grant([$a->id, $b->id])->assertOk();
        $ta = $this->enter($a, $this->normalToken($a));
        $tb = $this->enter($b, $this->normalToken($b));
        $this->flushHeaders();
        $this->grant([$a->id])->assertOk()->assertJsonPath('data.revoked.0', $b->id);
        $this->req('GET', '/api/v1/auth/me', $ta)->assertOk();
        $this->req('GET', '/api/v1/auth/me', $tb)->assertUnauthorized();
    }

    public function test_expiry_idle_and_absolute_limits(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();

        // 授权到期
        $dlg = $this->enter($u, $normal);
        DB::table('jdy2_delegate_grants')->update(['expires_at' => now()->subSecond()]);
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();

        // 绝对 8 小时（即使有人把 expires_at 改长）
        DB::table('jdy2_delegate_grants')->update(['expires_at' => now()->addDays(3)]);
        $dlg = $this->enter($u, $normal);
        PersonalAccessToken::findToken($dlg)->forceFill(['created_at' => now()->subHours(9), 'expires_at' => now()->addDay(), 'last_used_at' => now()])->save();
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();

        // 空闲 30 分钟（+ 降频宽限 5 分钟）
        $dlg = $this->enter($u, $normal);
        PersonalAccessToken::findToken($dlg)->forceFill(['last_used_at' => now()->subMinutes(40)])->save();
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();

        // token 自身的 expires_at 不超过授权到期
        DB::table('jdy2_delegate_grants')->update(['expires_at' => now()->addHour()]);
        $dlg = $this->enter($u, $normal);
        $this->assertTrue(PersonalAccessToken::findToken($dlg)->expires_at->lte(now()->addHour()->addSecond()));
        $this->req('GET', '/api/v1/auth/me', $normal)->assertOk();
    }

    public function test_frozen_partner_account_cannot_use_delegate_token(): void
    {
        $u = $this->partner();
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $this->normalToken($u));
        $u->forceFill(['status' => AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN])->save();
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();
    }

    public function test_single_session_per_person_per_delegation(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();
        $first = $this->enter($u, $normal);
        $second = $this->enter($u, $normal);
        $this->req('GET', '/api/v1/auth/me', $first)->assertUnauthorized();
        $this->req('GET', '/api/v1/auth/me', $second)->assertOk();
        $this->req('GET', '/api/v1/auth/me', $normal)->assertOk();
        // 只剩一枚委托 token + 一枚普通 token
        $this->assertSame(2, $u->tokens()->count());
    }

    public function test_exit_deletes_only_the_delegate_token(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $normal);
        $this->req('POST', '/api/v1/auth/delegate/exit', $normal)->assertStatus(403);
        $this->req('POST', '/api/v1/auth/delegate/exit', $dlg)->assertOk();
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertUnauthorized();
        $this->req('GET', '/api/v1/auth/me', $normal)->assertOk();
    }

    public function test_code_is_one_time_owned_and_short_lived(): void
    {
        $u = $this->partner('13900000001');
        $other = $this->partner('13900000002');
        $normal = $this->normalToken($u);
        $otherNormal = $this->normalToken($other);
        $this->grant([$u->id, $other->id])->assertOk();

        $code = $this->code($u);
        $this->exchange($otherNormal, $code)->assertStatus(403);          // 别人的码
        $this->exchange($normal, $code)->assertOk();                      // 他人试过一次不影响本人
        $this->exchange($normal, $code)->assertStatus(403);               // 只能用一次

        $expired = $this->code($u, 'production', 10);
        DB::table('jdy2_delegate_enter_codes')->where('code_hash', hash('sha256', $expired))->update(['expires_at' => now()->subSecond()]);
        $this->exchange($normal, $expired)->assertStatus(403);

        $this->exchange($normal, 'not-a-real-code-1234567890')->assertStatus(403);
        // 没登录不能换
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson('/api/v1/auth/delegate/exchange', ['code' => $this->code($u)])->assertUnauthorized();
    }

    public function test_delegate_token_cannot_do_account_level_things(): void
    {
        $u = $this->partner();
        $normal = $this->normalToken($u);
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $normal);

        $this->req('POST', '/api/v1/auth/delegate/exchange', $dlg, ['code' => $this->code($u)])->assertStatus(403);
        $this->req('POST', '/api/v1/auth/change-password', $dlg, ['current_password' => 'secret123', 'password' => 'newpass123'])->assertStatus(403);
        $this->req('POST', '/api/v1/auth/create-enterprise', $dlg, ['company_name' => 'x'])->assertStatus(403);
        $this->req('POST', '/api/v1/auth/logout-all', $dlg)->assertStatus(403);
        $this->req('GET', '/api/v1/auth/memberships', $dlg)->assertStatus(403);
        $this->req('POST', '/api/v1/auth/wechat/bind', $dlg, [])->assertStatus(403);
        $this->req('GET', '/api/v1/users', $dlg)->assertStatus(403);
        // 403 不是 401：委托会话本身还在
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertOk();
    }

    public function test_sso_scoped_token_cannot_exchange(): void
    {
        $u = $this->partner();
        $t = $u->createToken('bridge', ['*', 'jdy2:sso-company-scoped'], now()->addDay());
        $t->accessToken->company_id = self::PARTNER_CO;
        $t->accessToken->save();
        $this->grant([$u->id])->assertOk();
        $this->exchange($t->plainTextToken, $this->code($u))->assertStatus(403);
    }

    public function test_sandbox_companies_reject_regular_members_and_production_grants(): void
    {
        $u = $this->partner();
        $this->withHeaders(['X-Internal-Service-Token' => self::ITOK])
            ->putJson('/api/v1/internal/jdy2/sandbox-companies/500', ['delegation_id' => self::DLG])->assertOk();

        $this->postJson('/api/v1/user-companies/ensure', ['user_id' => $u->id, 'company_id' => 500])
            ->assertStatus(409)->assertJsonPath('code', 'SANDBOX_COMPANY_MEMBERS_FORBIDDEN');
        $this->postJson('/api/v1/user-companies/ensure-batch', ['company_id' => 500, 'items' => [['user_id' => $u->id]]])
            ->assertStatus(409);

        $this->grant([$u->id], 'active', 'production', 500)->assertStatus(409);
        $this->grant([$u->id], 'active', 'sandbox', 500)->assertOk();
        $dlg = $this->enter($u, $this->normalToken($u), 'sandbox');
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertOk()->assertJsonPath('delegate.mode', 'sandbox')->assertJsonPath('company_id', 500);
    }

    public function test_grant_upsert_is_idempotent(): void
    {
        $u = $this->partner();
        $this->grant([$u->id])->assertOk();
        $dlg = $this->enter($u, $this->normalToken($u));
        $this->flushHeaders();
        $this->grant([$u->id])->assertOk()->assertJsonPath('data.tokens_revoked', 0);
        $this->req('GET', '/api/v1/auth/me', $dlg)->assertOk();
        $this->assertSame(1, DB::table('jdy2_delegate_grants')->count());
    }
}
