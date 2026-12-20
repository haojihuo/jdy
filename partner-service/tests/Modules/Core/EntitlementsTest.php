<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/** p_* 合并（多身份取大、开关取或、-1 不限、冻结身份不计）与计数（幂等、超限、归还） */
class EntitlementsTest extends CoreTestCase
{
    private function ent(): PartnerEntitlements
    {
        return app(PartnerEntitlements::class);
    }

    public function test_multi_membership_merge(): void
    {
        $sw = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $ch = $this->activeMembership(100, 'CHANNEL', 'CHANNEL_STD');
        $sid = $this->subjectId($sw);
        $this->assertSame($sid, $this->subjectId($ch));
        // 公海月度上限：认证 20、渠道 10 → 取大 20（Z12 共用 key）
        $this->assertSame(20, $this->ent()->value($sid, 'p_pool_monthly_claims'));
        $this->assertTrue($this->ent()->value($sid, 'p_directory_listed'));
        $this->assertSame('CERT', $this->ent()->value($sid, 'p_directory_badge'));
        $this->assertSame('T1', $this->ent()->value($sid, 'p_commission_tier'));
        // 能力并集
        $dir = app(PartnerDirectory::class);
        $this->assertTrue($dir->can($sw, 'CAP_DELEGATE_BUILD'));
        $this->assertFalse($dir->can($ch, 'CAP_DELEGATE_BUILD'));
        $this->assertTrue($dir->can($ch, 'CAP_REFERRAL'));
        // 两个身份都有 CAP_OUTREACH_POOL → pickMembership 需要指定
        $this->assertNull($dir->pickMembership($sid, 'CAP_OUTREACH_POOL'));
        $this->assertSame($sw, $dir->pickMembership($sid, 'CAP_DELEGATE_BUILD'));

        // 平台冻结认证身份 → 只剩渠道的 10；名录开关回到默认 false
        $this->lifecycle()->setFlag($sw, 'PLATFORM_FROZEN', true, '测试');
        $this->assertSame(10, $this->ent()->value($sid, 'p_pool_monthly_claims'));
        $this->assertFalse($this->ent()->value($sid, 'p_directory_listed'));
        $this->assertFalse($dir->can($sw, 'CAP_DELEGATE_BUILD'));
    }

    public function test_unlimited_wins_and_enum_takes_highest_tier(): void
    {
        $std = $this->activeMembership(100, 'SW_SP', 'SW_STD');
        $sid = $this->subjectId($std);
        $this->assertSame(1, $this->ent()->value($sid, 'p_concurrent_delegations'));
        $planId = DB::table('pt_plans')->where('code', 'SW_STD')->value('id');
        DB::table('pt_plan_entitlements')->where('plan_id', $planId)->where('key', 'p_concurrent_delegations')->update(['value' => -1]);
        $this->assertSame(-1, $this->ent()->value($sid, 'p_concurrent_delegations'));
        $this->assertSame(-1, $this->ent()->check($sid, 'p_concurrent_delegations', 999)['limit']);
        $this->assertTrue($this->ent()->check($sid, 'p_concurrent_delegations', 999)['allowed']);
    }

    public function test_capability_gate_on_entitlement(): void
    {
        // 自然人渠道：运行时只有 CAP_CONSOLE / CAP_REFERRAL（Z3），公海线索权益不生效
        $sid = $this->lifecycle()->ensureSubject(null, 77777, 'NATURAL_PERSON', '张三');
        $mid = $this->lifecycle()->createApplication($sid, 'CHANNEL', 'CHANNEL_STD', ['invited' => true]);
        $this->lifecycle()->activate($mid, ['payment_waived' => true]);
        $this->assertFalse(app(PartnerDirectory::class)->can($mid, 'CAP_OUTREACH_POOL'));
        $this->assertTrue(app(PartnerDirectory::class)->can($mid, 'CAP_REFERRAL'));
        $this->assertSame(0, $this->ent()->value($sid, 'p_pool_monthly_claims'));
    }

    public function test_acquire_is_idempotent_and_bounded(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_STD'); // 同时委托 1
        $sid = $this->subjectId($mid);
        $r1 = $this->ent()->acquire($sid, 'p_concurrent_delegations', 'dlg:1');
        $this->assertSame(1, $r1['used']);
        $this->assertFalse($r1['idempotent']);
        $r2 = $this->ent()->acquire($sid, 'p_concurrent_delegations', 'dlg:1');
        $this->assertTrue($r2['idempotent']);
        $this->assertSame(1, $r2['used']);
        try {
            $this->ent()->acquire($sid, 'p_concurrent_delegations', 'dlg:2');
            $this->fail('超限应拒绝');
        } catch (PartnerException $e) {
            $this->assertSame('PARTNER_QUOTA_EXCEEDED', $e->errorCode);
            $this->assertSame(402, $e->status);
            $this->assertSame(['key' => 'p_concurrent_delegations', 'limit' => 1, 'used' => 1], array_intersect_key($e->data, array_flip(['key', 'limit', 'used'])));
        }
        $this->ent()->release($sid, 'p_concurrent_delegations', 'dlg:1');
        $this->ent()->release($sid, 'p_concurrent_delegations', 'dlg:1'); // 幂等
        $this->assertSame(0, $this->ent()->check($sid, 'p_concurrent_delegations')['used']);
        $this->assertSame(1, $this->ent()->acquire($sid, 'p_concurrent_delegations', 'dlg:2')['used']);
    }

    public function test_internal_acquire_endpoint(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $body = ['company_id' => 100, 'key' => 'p_search_daily', 'idempotency_key' => 'search:1'];
        $this->postJson('/api/v1/internal/partner/acquire', $body, $this->internal())->assertOk()->assertJsonPath('data.used', 1);
        $this->postJson('/api/v1/internal/partner/acquire', $body, $this->internal())->assertOk()->assertJsonPath('data.idempotent', true);
        $this->postJson('/api/v1/internal/partner/check', ['company_id' => 100, 'capability' => 'CAP_OUTREACH_SEARCH', 'key' => 'p_search_daily'], $this->internal())
            ->assertOk()->assertJsonPath('data.membership_id', $mid)->assertJsonPath('data.limit', 50);
        $this->postJson('/api/v1/internal/partner/check', ['company_id' => 100, 'capability' => 'CAP_REFERRAL'], $this->internal())
            ->assertStatus(403)->assertJsonPath('code', 'CAPABILITY_DENIED');
        $this->getJson('/api/v1/internal/partner/entitlements/100', $this->internal())->assertOk()
            ->assertJsonPath('data.effective.entitlements.p_search_daily.value', 50);
        $this->getJson('/api/v1/internal/partner/entitlements/999', $this->internal())->assertOk()->assertJsonPath('data.subject', null);
    }

    public function test_grants_pushed_to_billing_on_activate(): void
    {
        $this->activeMembership(100, 'SW_SP', 'SW_GOLD');
        $put = array_values(array_filter($this->billingCalls, fn ($c) => $c['method'] === 'PUT' && $c['path'] === '/grants'));
        $this->assertNotEmpty($put);
        $items = json_decode(json_encode($put[0]['body']['items']), true);
        $this->assertSame(['value' => -1, 'mode' => 'OVERRIDE'], array_intersect_key((array) $items['max_cube_systems'], array_flip(['value', 'mode'])));
        $this->assertSame(50000, $items['ai_points']['value']);
        $this->assertSame('PARTNER', $put[0]['body']['source']);
    }

    /** 同一限制短时间内解除又加上：第二次的原因也要发出去 */
    public function test_flag_set_again_sends_the_second_reason(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_STD');
        foreach (['第一次原因', '第二次原因'] as $why) {
            $this->lifecycle()->setFlag($mid, 'PLATFORM_FROZEN', true, $why);
            $this->lifecycle()->setFlag($mid, 'PLATFORM_FROZEN', true, $why); // 没有变化，不重复通知
            $this->lifecycle()->setFlag($mid, 'PLATFORM_FROZEN', false, '解除');
        }
        $got = \Illuminate\Support\Facades\DB::table('pt_notify_outbox')->where('event', 'membership.flag_on')->where('channel', 'inbox')->where('role', 'SUPER_ADMIN')->pluck('vars')->all();
        $this->assertCount(2, $got);
        $this->assertStringContainsString('第二次原因', $got[1]);
    }
}
