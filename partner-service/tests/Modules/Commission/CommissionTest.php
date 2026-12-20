<?php

namespace Tests\Modules\Commission;

use App\Modules\Core\Contracts\PartnerTier;
use App\Modules\Core\Services\MenuContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Core\CoreTestCase;

/**
 * N2 推广佣金（partner 侧，product/20 §3 N2）：
 *   内部口 attribution（付款时刻的归属：无归属 / 有效 / 孤儿 / 解绑 / 付款早于绑定 / 付款后改绑按原伙伴 / 拉黑；等级假实现；口令）；
 *   伙伴端 overview / items / statements（转 billing，主体只从网关上下文推导）、提现（余额校验、走 WalletRefunds 双审）；菜单。
 */
class CommissionTest extends CoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'Asia/Shanghai'));
        $this->wallets = ['DEPOSIT' => 0, 'PREPAID' => 0, 'PROMO_EARNINGS' => 50000];
    }

    private function subject(int $companyId, string $status = 'NORMAL'): int
    {
        return (int) DB::table('pt_subjects')->insertGetId([
            'subject_type' => 'ENTERPRISE', 'company_id' => $companyId, 'display_name' => '伙伴'.$companyId, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function binding(int $companyId, int $subjectId, string $status = 'ACTIVE', string $boundAt = '2026-12-01 10:00:00'): int
    {
        return (int) DB::table('pr_bindings')->insertGetId([
            'company_id' => $companyId, 'subject_id' => $subjectId, 'status' => $status, 'source' => 'notify', 'bound_at' => $boundAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function attribution(int $companyId, string $at = '2026-12-10T10:00:00+08:00'): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/v1/internal/partner/commission/attribution?company_id='.$companyId.'&at='.urlencode($at), $this->internal(0, 'billing-service'));
    }

    public function test_attribution_cases(): void
    {
        $s1 = $this->subject(100);
        $s2 = $this->subject(200);
        // N1 等级接口（真接口 PartnerTier）在测试里换成固定实现：s1 / s2 = 成长；其他主体 = 付款时还不是伙伴 NONE
        $this->app->instance(PartnerTier::class, new class([$s1, $s2]) implements PartnerTier
        {
            public function __construct(private array $ids) {}

            public function tierAt(int $subjectId, \Carbon\CarbonInterface $at): array
            {
                return in_array($subjectId, $this->ids, true)
                    ? ['code' => 'GROWTH', 'first_rate_bp' => 2500, 'renew_rate_bp' => 1500, 'app_rate_bp' => 1500, 'name' => '成长合作伙伴', 'rank' => 2, 'config_version' => 1, 'since' => null]
                    : ['code' => 'NONE', 'first_rate_bp' => 0, 'renew_rate_bp' => 0, 'app_rate_bp' => 0, 'name' => '', 'rank' => 0, 'config_version' => 0, 'since' => null];
            }
        });
        $this->attribution(500)->assertOk()->assertJsonPath('data.attributed', false)->assertJsonPath('data.reason', 'no_binding');

        $b = $this->binding(501, $s1);
        $r = $this->attribution(501)->assertOk()->assertJsonPath('data.attributed', true)->assertJsonPath('data.subject_id', $s1)
            ->assertJsonPath('data.partner_company_id', 100)->assertJsonPath('data.binding_id', $b);
        $this->assertSame(['code' => 'GROWTH', 'first_rate_bp' => 2500, 'renew_rate_bp' => 1500, 'app_rate_bp' => 1500, 'source' => 'n1'], $r->json('data.tier'));
        // 付款那一刻没有等级（不是伙伴 / 已退出）→ 不分
        $s9 = $this->subject(900);
        $this->binding(509, $s9);
        $this->attribution(509)->assertJsonPath('data.attributed', false)->assertJsonPath('data.reason', 'not_partner_at_payment');
        // 等级接口异常 → 503，billing 稍后重试
        $this->app->instance(PartnerTier::class, new class implements PartnerTier
        {
            public function tierAt(int $subjectId, \Carbon\CarbonInterface $at): array
            {
                throw new \RuntimeException('boom');
            }
        });
        $this->attribution(501)->assertStatus(503)->assertJsonPath('code', 'UPSTREAM_UNAVAILABLE');
        // 套餐代码写法（PT_GROWTH）也统一成规则表的等级代码 GROWTH
        $this->app->instance(PartnerTier::class, new class implements PartnerTier
        {
            public function tierAt(int $subjectId, \Carbon\CarbonInterface $at): array
            {
                return ['code' => 'PT_GROWTH', 'first_rate_bp' => 2500, 'renew_rate_bp' => 1500, 'app_rate_bp' => 1500];
            }
        });
        $this->attribution(501)->assertJsonPath('data.tier.code', 'GROWTH');
        // 付款早于绑定
        $this->attribution(501, '2026-11-30T10:00:00+08:00')->assertJsonPath('data.attributed', false)->assertJsonPath('data.reason', 'bound_after_payment');

        // 孤儿 / 解绑：新付款不分
        $this->binding(502, $s1, 'ORPHAN');
        $this->attribution(502)->assertJsonPath('data.attributed', false)->assertJsonPath('data.reason', 'orphan');
        $this->binding(503, $s1, 'UNBOUND');
        $this->attribution(503)->assertJsonPath('data.reason', 'unbound');

        // 付款后（12-12）才改绑到 s2：付款那一刻（12-10）算 s1；改绑之后的付款算 s2
        $bid = $this->binding(504, $s2, 'ACTIVE', '2026-12-12 09:00:00');
        DB::table('pr_binding_changes')->insert([
            'company_id' => 504, 'binding_id' => $bid, 'action' => 'REBIND', 'from_subject_id' => $s1, 'to_subject_id' => $s2, 'reason' => 'x',
            'source' => 'platform', 'status' => 'EXECUTED', 'created_at' => '2026-12-11 09:00:00', 'updated_at' => '2026-12-12 09:00:00',
        ]);
        $this->attribution(504)->assertJsonPath('data.attributed', true)->assertJsonPath('data.subject_id', $s1);
        $this->attribution(504, '2026-12-13T10:00:00+08:00')->assertJsonPath('data.subject_id', $s2);
        // 付款后才转孤儿：付款那一刻仍是 s1
        $oid = $this->binding(505, $s1, 'ORPHAN');
        DB::table('pr_binding_changes')->insert([
            'company_id' => 505, 'binding_id' => $oid, 'action' => 'ORPHAN', 'from_subject_id' => $s1, 'to_subject_id' => null, 'reason' => 'x',
            'source' => 'system', 'status' => 'EXECUTED', 'created_at' => '2026-12-12 09:00:00', 'updated_at' => '2026-12-12 09:00:00',
        ]);
        $this->attribution(505)->assertJsonPath('data.attributed', true)->assertJsonPath('data.subject_id', $s1);
        $this->attribution(505, '2026-12-13T10:00:00+08:00')->assertJsonPath('data.reason', 'orphan');

        // 伙伴被拉黑
        $s3 = $this->subject(300, 'BLACKLISTED');
        $this->binding(506, $s3);
        $this->attribution(506)->assertJsonPath('data.reason', 'subject_inactive');

        // 口令
        $this->getJson('/api/v1/internal/partner/commission/attribution?company_id=501', ['X-Partner-Internal-Token' => 'wrong'])->assertStatus(403);
        $this->getJson('/api/v1/internal/partner/commission/attribution', $this->internal())->assertStatus(422);
    }

    public function test_partner_endpoints_forward_to_billing_with_own_subject(): void
    {
        $mid = $this->activeMembership(100);
        $sid = $this->subjectId($mid);
        $this->billingHook = function (string $method, string $path) use ($sid) {
            if (str_starts_with($path, '/commission/subjects/')) {
                return Http::response(['code' => 'OK', 'data' => ['path' => $path, 'subject_id' => $sid, 'items' => [], 'total' => 0]]);
            }

            return null;
        };
        $this->getJson('/api/v1/partner/commission/overview', $this->gw(100))->assertOk()
            ->assertJsonPath('data.path', '/commission/subjects/'.$sid.'/overview')->assertJsonPath('data.can_withdraw', true);
        $this->assertStringContainsString('company_id=100', (string) collect(Http::recorded())->map(fn ($p) => $p[0]->url())->filter(fn ($u) => str_contains($u, '/overview'))->last());
        $this->getJson('/api/v1/partner/commission/items?status=DUE&page=2', $this->gw(100))->assertOk()->assertJsonPath('data.path', '/commission/subjects/'.$sid.'/items');
        $this->getJson('/api/v1/partner/commission/statements', $this->gw(100))->assertOk()->assertJsonPath('data.path', '/commission/subjects/'.$sid.'/statements');
        $this->getJson('/api/v1/partner/commission/statements/9', $this->gw(100))->assertOk()->assertJsonPath('data.path', '/commission/subjects/'.$sid.'/statements/9');
        // 不是伙伴的企业
        $this->getJson('/api/v1/partner/commission/overview', $this->gw(999))->assertStatus(404);
        // 非团队成员（普通员工）
        $this->getJson('/api/v1/partner/commission/overview', $this->gw(100, 77, 'member'))->assertStatus(403);
        // 开关关
        config(['commission.enabled' => false]);
        $this->getJson('/api/v1/partner/commission/overview', $this->gw(100))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
    }

    public function test_withdraw_goes_through_dual_review(): void
    {
        $mid = $this->activeMembership(100);
        $this->postJson('/api/v1/partner/commission/withdraw', ['amount_cents' => 60000], $this->gw(100))->assertStatus(402)->assertJsonPath('data.available_cents', 50000);
        // billing 的推广收益钱包配了提现双人：第一次调回 DUAL_REVIEW_REQUIRED → 进平台双审单 WALLET_REFUND
        $this->billingHook = function (string $method, string $path) {
            if ($path === '/typed-wallets/refund-to-cash') {
                return Http::response(['code' => 'DUAL_REVIEW_REQUIRED', 'message' => '需要双人'], 409);
            }

            return null;
        };
        $r = $this->postJson('/api/v1/partner/commission/withdraw', ['amount_cents' => 30000, 'idempotency_key' => 'w1'], $this->gw(100))->assertOk()
            ->assertJsonPath('data.status', 'REVIEW');
        $req = DB::table('pt_admin_requests')->where('id', $r->json('data.admin_request_id'))->first();
        $this->assertNotNull($req);
        $p = json_decode((string) $req->payload, true);
        $this->assertSame(['refund-to-cash', 100, 'PROMO_EARNINGS', 30000], [$p['op'], $p['company_id'], $p['wallet_code'], $p['amount_cents']]);
        $this->assertStringStartsWith('commission-withdraw:'.$this->subjectId($mid).':w1', $p['idempotency_key']);
        // 普通员工不能提现
        $this->postJson('/api/v1/partner/commission/withdraw', ['amount_cents' => 1], $this->gw(100, 77, 'member'))->assertStatus(403);
    }

    /** R18：提现申请先占额度——还没复核的提现从可提额里扣掉，挂不出超过余额的单子；驳回后额度回来 */
    public function test_withdraw_requests_cannot_exceed_balance(): void
    {
        $this->activeMembership(100);
        $this->wallets['PROMO_EARNINGS'] = 9975;
        $this->billingHook = fn (string $method, string $path) => $path === '/typed-wallets/refund-to-cash'
            ? Http::response(['code' => 'DUAL_REVIEW_REQUIRED', 'message' => '需要双人'], 409) : null;
        $w = fn (int $amount, string $key) => $this->postJson('/api/v1/partner/commission/withdraw', ['amount_cents' => $amount, 'idempotency_key' => $key], $this->gw(100));
        $w(5000, 'a')->assertOk()->assertJsonPath('data.status', 'REVIEW');
        $w(3000, 'b')->assertOk();
        $w(3000, 'c')->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE')
            ->assertJsonPath('data.pending_cents', 8000)->assertJsonPath('data.withdrawable_cents', 1975);
        $w(1975, 'd')->assertOk();
        $w(1, 'e')->assertStatus(402);
        $this->assertSame(9975, (int) collect(DB::table('pt_admin_requests')->where('action', 'WALLET_REFUND')->where('status', 'PENDING')->pluck('payload'))
            ->sum(fn ($p) => json_decode((string) $p, true)['amount_cents']));
        // 驳回一张，额度回来
        $first = (int) DB::table('pt_admin_requests')->where('action', 'WALLET_REFUND')->orderBy('id')->value('id');
        $this->postJson("/api/v1/partner/admin/reviews/{$first}/reject", ['note' => '不批'], $this->admin(903))->assertOk();
        $w(5000, 'f')->assertOk();
        // 别的企业、别的钱包不占用这家的额度
        $this->assertSame(0, \App\Modules\Core\Services\WalletRefunds::pendingCents(101, 'PROMO_EARNINGS'));
        $this->assertSame(0, \App\Modules\Core\Services\WalletRefunds::pendingCents(100, 'DEPOSIT'));
    }

    public function test_menu_items(): void
    {
        $this->activeMembership(100);
        Cache::flush();
        $m = app(MenuContext::class)->build(100, 10, 'super_admin', false);
        $this->assertContains('partner-center_earnings', $m['partner_center']['items']);
        $p = app(MenuContext::class)->build(1, 900, 'super_admin', true);
        $this->assertContains('platform-manage_partner-commission', $p['platform']);
        config(['commission.enabled' => false]);
        Cache::flush();
        $this->assertNotContains('partner-center_earnings', app(MenuContext::class)->build(100, 10, 'super_admin', false)['partner_center']['items']);
        $this->assertNotContains('platform-manage_partner-commission', app(MenuContext::class)->build(1, 900, 'super_admin', true)['platform']);
    }
}
