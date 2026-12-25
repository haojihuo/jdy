<?php

namespace Tests\Modules\Service;

use App\Modules\Core\Services\Features;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** MS2 · Service：服务行履约工单、里程碑验收与结算明细、接单超时退款、终止比例、委托开关关（待开通）、权限与跨企业、K14 */
class ServiceFlowTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
    }

    private function settlementItems(): array
    {
        $out = [];
        foreach (DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->orderBy('id')->get() as $o) {
            $p = json_decode($o->payload, true);
            if (($p['op'] ?? 'items') === 'items') {
                foreach ($p['items'] as $it) {
                    $out[] = $it;
                }
            }
        }

        return $out;
    }

    public function test_milestones_accept_settle_and_complete(): void
    {
        [$pid, $sid] = $this->serviceProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->pay($no); // 回调重放：工单只建一张
        $this->assertSame(1, DB::table('mkv_work_orders')->count());
        $wo = $this->wo($no);
        $this->assertSame('PENDING_ACCEPT', $wo->status);
        $this->assertSame('IN_SERVICE', DB::table('mkt_order_lines')->where('order_no', $no)->value('status'));
        $this->assertSame([40000, 60000], DB::table('mkv_milestones')->where('work_order_id', $wo->id)->orderBy('no')->pluck('pay_cents')->map(fn ($v) => (int) $v)->all());
        // P8：外发箱建合作
        $this->outbox();
        $this->assertSame(501, (int) $this->wo($no)->cooperation_id);
        $this->assertSame('cooperations', $this->fulfilCalls[0][0]);
        $this->assertSame(7, $this->fulfilCalls[0][2]['subject_id']);

        // 权限：别的企业看不到；成员不能验收；别的伙伴看不到
        $this->getJson("/api/v1/market/services/{$wo->wo_no}", $this->gw(6))->assertStatus(404);
        $this->seller(8);
        $this->postJson("/api/v1/market/partner/service-orders/{$wo->wo_no}/accept", [], $this->gw(80))->assertStatus(404);
        $this->postJson("/api/v1/market/services/{$wo->wo_no}/start", [], $this->gw(5, 10, 'super_admin', false, 77))->assertStatus(403)->assertJsonPath('code', 'DELEGATE_FORBIDDEN');

        $this->seller(7);
        $base = "/api/v1/market/partner/service-orders/{$wo->wo_no}";
        $this->postJson("$base/accept", [], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'TO_START');
        $this->postJson("$base/accept", [], $this->gw(70))->assertStatus(409);
        $this->postJson("$base/start", [], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'IN_SERVICE');
        $this->postJson("$base/submit", ['milestone_no' => 2, 'deliverable' => ['note' => 'x']], $this->gw(70))->assertStatus(409);
        $this->postJson("$base/submit", ['milestone_no' => 1, 'deliverable' => ['note' => '需求说明书']], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'TO_ACCEPT');

        $this->postJson("/api/v1/market/services/{$wo->wo_no}/accept", ['milestone_no' => 1], $this->gw(5, 11, 'member'))->assertStatus(403);
        $this->postJson("/api/v1/market/services/{$wo->wo_no}/reject", ['milestone_no' => 1], $this->gw(5))->assertStatus(422);
        $this->postJson("/api/v1/market/services/{$wo->wo_no}/accept", ['milestone_no' => 1], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'IN_SERVICE');
        $items = $this->settlementItems();
        $this->assertCount(1, $items);
        $this->assertSame(40000, $items[0]['basis_cents']);
        $this->assertSame(1, $items[0]['milestone_no']);
        $this->assertSame($no.':1:7:1:SALE', $items[0]['idempotency_key']);
        $this->assertFalse($items[0]['line_final']);
        $this->assertSame(Clock::now()->addDays(3)->format('Y-m-d'), substr($items[0]['settle_due_at'], 0, 10)); // 验收 + 3 天（商品没另设售后期）

        $this->postJson("$base/submit", ['milestone_no' => 2, 'deliverable' => ['note' => '上线']], $this->gw(70))->assertOk();
        // 7 天不验收自动验收
        $this->travel(8)->days();
        $this->artisan('market:service-sweep')->assertExitCode(0);
        $this->travelBack();
        $wo = $this->wo($no);
        $this->assertSame('COMPLETED', $wo->status);
        $this->assertSame('auto', DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('no', 2)->value('accepted_by'));
        $this->assertSame('DELIVERED', DB::table('mkt_order_lines')->where('order_no', $no)->value('status'));
        $items = $this->settlementItems();
        $this->assertCount(2, $items);
        $this->assertTrue($items[1]['line_final']);
        $this->assertSame(100000, array_sum(array_column($items, 'basis_cents')));
        $this->assertNotNull($wo->settle_finalized_at);
        // 评分事件 market.service.accepted 两条
        $this->assertSame(2, DB::table('mkt_outbox')->where('kind', 'PARTNER_EVENT')->where('payload', 'like', '%market.service.accepted%')->count());
    }

    public function test_accept_timeout_full_refund_and_score_event(): void
    {
        [, $sid] = $this->serviceProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->travel(49)->hours();
        $this->artisan('market:service-sweep')->assertExitCode(0);
        $this->travelBack();
        $wo = $this->wo($no);
        $this->assertSame('CLOSED_REFUNDED', $wo->status);
        $this->assertSame(100000, (int) $wo->refund_planned_cents);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/refunds') && $r['idempotency_key'] === 'svc:'.$wo->wo_no.':close');
        $this->assertTrue(DB::table('mkt_outbox')->where('kind', 'PARTNER_EVENT')->where('payload', 'like', '%market.service.milestone_overdue%')->exists());
        // 全额退：不推任何结算明细
        $this->assertSame([], $this->settlementItems());
    }

    /** 新规则：开工后不能自助终止；工单状态不能动；平台裁定照旧能终止 */
    public function test_terminate_is_closed_for_new_orders_but_platform_can_decide(): void
    {
        [, $sid] = $this->serviceProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->outbox();
        $wo = $this->wo($no);
        $this->seller(7);
        $p = "/api/v1/market/partner/service-orders/{$wo->wo_no}";
        $b = "/api/v1/market/services/{$wo->wo_no}";
        $this->postJson("$p/accept", [], $this->gw(70))->assertOk();
        $this->postJson("$p/start", [], $this->gw(70))->assertOk();
        $this->postJson("$b/cancel", ['reason' => 'x'], $this->gw(5))->assertStatus(409);
        $this->postJson("$b/terminate", ['ratio_bp' => 5000, 'reason' => 'x'], $this->gw(5))->assertStatus(403)->assertJsonPath('code', 'REFUND_CLOSED');
        $this->postJson("$p/terminate", ['ratio_bp' => 5000, 'reason' => 'x'], $this->gw(70))->assertStatus(403);
        $this->assertSame('IN_SERVICE', $this->wo($no)->status);
        $this->assertSame(0, DB::table('mkt_refunds')->count());
        $this->postJson("$b/intervene", ['reason' => '谈不拢'], $this->gw(5))->assertOk();
        $this->postJson("/api/v1/market/admin/services/{$wo->wo_no}/arbitrate", ['decision' => 'terminate', 'ratio_bp' => 2000, 'note' => '各让一步'], $this->admin())->assertOk()->assertJsonPath('data.status', 'TERMINATED');
        $this->assertSame('service_terminate', DB::table('mkt_refunds')->value('category'));
    }

    /** 没开工那一类也关掉时：取消、拒单、超时都不改工单，超时告诉平台 */
    public function test_not_started_switch_off_leaves_work_order_untouched(): void
    {
        DB::table('mkt_settings')->insert(['key' => 'refund_switch.service_not_started', 'value' => 'off', 'updated_at' => now()]);
        [, $sid] = $this->serviceProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $wo = $this->wo($no);
        $this->seller(7);
        $this->postJson("/api/v1/market/services/{$wo->wo_no}/cancel", ['reason' => 'x'], $this->gw(5))->assertStatus(403)->assertJsonPath('code', 'REFUND_CLOSED');
        $this->postJson("/api/v1/market/partner/service-orders/{$wo->wo_no}/reject", ['reason' => 'x'], $this->gw(70))->assertStatus(403);
        DB::table('mkv_work_orders')->update(['accept_due_at' => '2020-01-01 00:00:00']);
        app(\App\Modules\Service\Services\WorkOrders::class)->sweep();
        $this->assertSame(['PENDING_ACCEPT', 0], [$this->wo($no)->status, DB::table('mkt_refunds')->count()]);
    }

    public function test_terminate_by_agreement_keeps_ratio_and_balances_settlement(): void
    {
        DB::table('mkt_settings')->where('key', 'refund_rules.effective_at')->update(['value' => '2099-01-01 00:00:00']); // 改规则以前的订单，按旧规则
        [, $sid] = $this->serviceProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->seller(7);
        $wo = $this->wo($no);
        $p = "/api/v1/market/partner/service-orders/{$wo->wo_no}";
        $b = "/api/v1/market/services/{$wo->wo_no}";
        $this->postJson("$p/accept", [], $this->gw(70))->assertOk();
        $this->postJson("$p/start", [], $this->gw(70))->assertOk();
        $this->postJson("$p/submit", ['milestone_no' => 1, 'deliverable' => ['note' => 'a']], $this->gw(70))->assertOk();
        $this->postJson("$b/accept", ['milestone_no' => 1], $this->gw(5))->assertOk();
        // 买家申请终止，提议进行中里程碑伙伴保留 50%；发起方不能自己同意
        $this->postJson("$b/terminate", ['ratio_bp' => 5000, 'reason' => '需求变了'], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'TERMINATING');
        $this->postJson("$b/respond-terminate", ['decision' => 'agree'], $this->gw(5))->assertStatus(403);
        $this->postJson("$p/respond-terminate", ['decision' => 'agree'], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'TERMINATED');
        $wo = $this->wo($no);
        $this->assertSame(30000, (int) $wo->refund_planned_cents);
        // 里程碑 1 全额、里程碑 2 保留 50%；退款已到账（BillingFake 默认直接退）→ 立即补齐行恒等式：99 号明细 30000（line_final）+ 冲回 30000
        $this->artisan('market:service-sweep')->assertExitCode(0);
        $items = $this->settlementItems();
        $this->assertSame([40000, 30000, 30000], array_column($items, 'basis_cents'));
        $this->assertSame([1, 2, 99], array_column($items, 'milestone_no'));
        $this->assertTrue($items[2]['line_final']);
        $this->assertSame(100000, array_sum(array_column($items, 'basis_cents')));
        $rev = DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->where('payload', 'like', '%"reverse"%')->first();
        $this->assertNotNull($rev);
        $this->assertSame(30000, json_decode($rev->payload, true)['body']['basis_cents']);
    }

    public function test_reject_three_times_goes_platform_and_arbitration(): void
    {
        [, $sid] = $this->serviceProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->seller(7);
        $wo = $this->wo($no);
        $p = "/api/v1/market/partner/service-orders/{$wo->wo_no}";
        $this->postJson("$p/accept", [], $this->gw(70))->assertOk();
        $this->postJson("$p/start", [], $this->gw(70))->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson("$p/submit", ['milestone_no' => 1, 'deliverable' => ['note' => 'v'.$i]], $this->gw(70))->assertOk();
            $this->postJson("/api/v1/market/services/{$wo->wo_no}/reject", ['milestone_no' => 1, 'reason' => '不行'], $this->gw(5))->assertOk();
        }
        $this->assertSame('INTERVENING', $this->wo($no)->status);
        $this->postJson("/api/v1/market/admin/services/{$wo->wo_no}/arbitrate", ['decision' => 'terminate', 'ratio_bp' => 2000, 'note' => '各让一步'], $this->gw(5))->assertStatus(403);
        $this->postJson("/api/v1/market/admin/services/{$wo->wo_no}/arbitrate", ['decision' => 'terminate', 'ratio_bp' => 2000, 'note' => '各让一步'], $this->admin())
            ->assertOk()->assertJsonPath('data.status', 'TERMINATED');
        $this->assertSame(100000 - 8000, (int) $this->wo($no)->refund_planned_cents);
    }

    public function test_delegation_switch_off_waits_activation_then_activates(): void
    {
        [, $sid] = $this->serviceProduct(['delegation_types' => ['data']]);
        $this->fulfil['delegation-drafts'] = fn () => Http::response(['code' => 'FEATURE_DISABLED', 'message' => '功能暂未开放', 'data' => ['feature' => 'delegation']], 403);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->outbox();
        $wo = $this->wo($no);
        $this->assertSame('WAITING_ACTIVATION', $wo->status);
        $this->assertSame('DISABLED', $wo->delegation_state);
        $this->assertNull($wo->accept_due_at);
        // 待开通不起算接单时限
        $this->travel(50)->hours();
        $this->artisan('market:service-sweep')->assertExitCode(0);
        $this->assertSame('WAITING_ACTIVATION', $this->wo($no)->status);
        // 委托开关打开：定时重试生成草稿 → 待接单
        unset($this->fulfil['delegation-drafts']);
        $this->outbox();
        $this->travelBack();
        $wo = $this->wo($no);
        $this->assertSame('PENDING_ACCEPT', $wo->status);
        $this->assertSame('DRAFT', $wo->delegation_state);
        $this->assertSame(601, (int) $wo->delegation_id);
        // 启动前要委托生效
        $this->seller(7);
        $p = "/api/v1/market/partner/service-orders/{$wo->wo_no}";
        $this->postJson("$p/accept", [], $this->gw(70))->assertOk();
        $this->postJson("$p/start", [], $this->gw(70))->assertStatus(409);
        $this->postJson('/api/v1/internal/market/partner-events', ['event_uid' => 'pmf:d1', 'type' => 'fulfil.delegation.accepted', 'work_order_no' => $wo->wo_no, 'delegation_id' => 601],
            $this->internal('partner'))->assertOk();
        $this->assertSame('ACTIVE', $this->wo($no)->delegation_state);
        $this->postJson("$p/start", [], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'IN_SERVICE');
    }

    public function test_k14_service_not_sold_standalone_when_switch_off(): void
    {
        [, $sid] = $this->serviceProduct();
        Features::override(['service_standalone' => false]);
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5))->assertJsonPath('code', 'SERVICE_STANDALONE_DISABLED');
        $this->assertSame(0, DB::table('mkt_orders')->count());
    }

    public function test_buyer_cancel_before_start_full_refund(): void
    {
        [, $sid] = $this->serviceProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $wo = $this->wo($no);
        $this->postJson("/api/v1/market/services/{$wo->wo_no}/cancel", ['reason' => '买错了'], $this->gw(5, 11, 'member'))->assertStatus(403);
        $this->postJson("/api/v1/market/services/{$wo->wo_no}/cancel", ['reason' => '买错了'], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'CLOSED_REFUNDED');
        $this->assertFalse(DB::table('mkt_outbox')->where('kind', 'PARTNER_EVENT')->where('payload', 'like', '%milestone_overdue%')->exists());
    }
}
