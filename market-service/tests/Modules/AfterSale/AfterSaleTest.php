<?php

namespace Tests\Modules\AfterSale;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Trade\BillingFake;
use Tests\TestCase;

/** 售后：未安装自助退（含收授权）、K4、K3 组合部分退、质量售后状态机、伙伴越权、先行赔付双人（K5） */
class AfterSaleTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
        $this->oldRules(); // 这里测的是改规则以前的订单，按旧规则走完；新规则见 Refund/RefundRulesTest
    }

    private function paidOrder(array $items, int $company = 5): string
    {
        $no = $this->buy($company, $items);
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();

        return $no;
    }

    public function test_unused_refund_is_automatic_and_revokes_license(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
        $no = $this->paidOrder([['sku_id' => $sid]]);
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'UNUSED_REFUND', 'line_nos' => [1], 'reason' => '买错了'], $this->gw(5, 11, 'member'))->assertStatus(403);
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'UNUSED_REFUND', 'line_nos' => [1], 'reason' => '买错了'], $this->gw(6))->assertStatus(404);
        $a = $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'UNUSED_REFUND', 'line_nos' => [1], 'reason' => '买错了'], $this->gw(5))->assertOk()->json('data');
        $this->assertSame('DONE', DB::table('mka_after_sales')->where('id', $a['id'])->value('status'));
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $this->assertSame('REFUNDED', $line->status);
        $this->assertSame(8000, (int) $line->refunded_cents);
        $this->assertSame('REFUNDED', DB::table('lic_licenses')->where('id', $line->license_id)->value('state'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/refunds') && $r->method() === 'POST' && $r['lines'] === [['line_no' => 1, 'amount_cents' => 8000]]
            && $r['idempotency_key'] === 'as:'.$a['as_no'] && $r['after_sale_no'] === $a['as_no'] && ! isset($r['approver_id']));
        // 同一行不能再退
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'UNUSED_REFUND', 'line_nos' => [1], 'reason' => 'x'], $this->gw(5))->assertStatus(409);
    }

    public function test_k4_copy_installed_not_refundable(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paidOrder([['sku_id' => $sid]]);
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['status' => 'DELIVERED', 'installed_at' => now(), 'delivered_at' => now()]);
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'UNUSED_REFUND', 'line_nos' => [1], 'reason' => 'x'], $this->gw(5))
            ->assertStatus(409)->assertJsonPath('code', 'AFTERSALE_NOT_ALLOWED');
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'MANAGED_NO_REASON', 'line_nos' => [1], 'reason' => 'x'], $this->gw(5))
            ->assertStatus(409)->assertJsonPath('code', 'AFTERSALE_NOT_ALLOWED');
    }

    public function test_k3_bundle_partial_refund(): void
    {
        [$a, $sa] = $this->makeProduct([], ['list_price_cents' => 30000]);
        [$b, $sb] = $this->makeProduct([], ['list_price_cents' => 20000]);
        [$c, $sc] = $this->makeProduct([], ['list_price_cents' => 10000]);
        [$bid, $bsku] = $this->makeProduct(['product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER'], ['list_price_cents' => 48000], false);
        foreach ([[$a, $sa], [$b, $sb], [$c, $sc]] as $i => [$p, $s]) {
            DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $bid, 'child_product_id' => $p, 'child_sku_id' => $s, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
        $no = $this->paidOrder([['sku_id' => $bsku]]);
        $this->assertSame(48000, (int) DB::table('mkt_order_lines')->where('order_no', $no)->sum('pay_cents'));
        $lineB = (int) DB::table('mkt_order_lines')->where('order_no', $no)->where('product_id', $b)->value('line_no');
        $as = $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'BUNDLE_PARTIAL', 'line_nos' => [$lineB], 'reason' => '不要 B'], $this->gw(5))->assertOk()->json('data');
        // 480 − (300 + 100) = 80
        $this->assertSame(8000, $as['request_cents']);
        $this->assertSame(8000, (int) DB::table('mkt_order_lines')->where('order_no', $no)->sum('refunded_cents'));
        $this->assertSame('ACTIVE', DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $a)->value('state'));
        // 退回的 B：钱退 80（< 实付），但整行退货、授权收回（不然保留 A 的价钱拿到两个）
        $this->assertSame('REFUNDED', DB::table('mkt_order_lines')->where('order_no', $no)->where('product_id', $b)->value('status'));
        $this->assertSame('REFUNDED', DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $b)->value('state'));
        $this->assertSame('ACTIVE', DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $c)->value('state'));
    }

    public function test_quality_flow_partner_and_platform(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $no = $this->paidOrder([['sku_id' => $sid]]);
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['status' => 'DELIVERED', 'installed_at' => now(), 'delivered_at' => now()]);
        $a = $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'QUALITY', 'line_nos' => [1], 'reason' => '打不开'], $this->gw(5))->assertOk()->json('data');
        $this->assertSame('PARTNER_HANDLING', $a['status']);
        $this->assertTrue((bool) DB::table('mkt_order_lines')->where('order_no', $no)->value('aftersale_open'));
        // 别的伙伴 / 平台都不能替伙伴处理
        $this->sellerCtx = ['subject_id' => 8, 'team_roles' => ['owner']];
        $this->postJson("/api/v1/market/partner/after-sales/{$a['id']}/agree", [], $this->gw(80))->assertStatus(404);
        $this->postJson("/api/v1/market/admin/after-sales/{$a['id']}/agree", [], $this->admin())->assertStatus(403);
        $this->sellerCtx = ['subject_id' => 7, 'team_roles' => ['sales']];
        $this->getJson("/api/v1/market/partner/after-sales/{$a['id']}", $this->gw(70))->assertOk()->assertJsonMissingPath('data.company_id');
        // 平台不能在伙伴处理阶段裁定（状态机）
        $this->postJson("/api/v1/market/admin/after-sales/{$a['id']}/arbitrate", ['winner' => 'BUYER'], $this->admin())->assertStatus(409);
        DB::table('mka_after_sales')->where('id', $a['id'])->update(['status' => 'PARTNER_REJECTED', 'buyer_deadline_at' => Clock::now()->addDays(7)->format('Y-m-d H:i:s')]);
        $this->postJson("/api/v1/market/after-sales/{$a['id']}/escalate", ['note' => '不认可'], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PLATFORM_ARBITRATION');
        $this->postJson("/api/v1/market/admin/after-sales/{$a['id']}/arbitrate", ['winner' => 'PARTNER', 'note' => '证据不足'], $this->admin())->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertFalse((bool) DB::table('mkt_order_lines')->where('order_no', $no)->value('aftersale_open'));
    }

    public function test_partner_timeout_counts_as_agree(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $no = $this->paidOrder([['sku_id' => $sid]]);
        $a = $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'QUALITY', 'line_nos' => [1], 'reason' => 'x'], $this->gw(5))->json('data');
        $this->travelTo(Clock::now()->addHours(49));
        $this->artisan('market:aftersale-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame('DONE', DB::table('mka_after_sales')->where('id', $a['id'])->value('status'));
    }

    public function test_k5_compensation_needs_two_admins(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70], ['list_price_cents' => 5000]);
        $no = $this->paidOrder([['sku_id' => $sid]]);
        $c = $this->postJson('/api/v1/market/admin/compensations', ['order_no' => $no, 'lines' => [['line_no' => 1, 'amount_cents' => 3000]], 'reason' => '伙伴失联'], $this->admin(900))
            ->assertOk()->json('data');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$c['review_id']}/approve", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$c['review_id']}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('RECOVERING', DB::table('mka_compensations')->where('id', $c['id'])->value('status'));
        $this->assertSame(3000, (int) DB::table('mkt_order_lines')->where('order_no', $no)->value('refunded_cents'));
        // 已在 market 两人审核：billing 退款带 operator_id = 发起人、approver_id = 审批人
        Http::assertSent(fn ($r) => str_contains($r->url(), '/refunds') && $r->method() === 'POST' && $r['operator_id'] === 900 && $r['approver_id'] === 901 && $r['idempotency_key'] === 'cp:'.$c['comp_no']);
        // K5 向伙伴追偿走 compensation-recover（与明细是否已推无关），同一笔赔付不再普通冲回
        $rec = DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->where('payload', 'like', '%compensation_recover%')->first();
        $this->assertNotNull($rec);
        $this->assertSame(['idempotency_key' => 'cp:'.$c['comp_no'].':1', 'amount_cents' => 3000, 'compensation_no' => $c['comp_no'], 'order_no' => $no, 'line_no' => 1, 'reason' => '平台先行赔付追偿'],
            json_decode($rec->payload, true)['body']);
        $this->assertFalse(DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->where('payload', 'like', '%"op":"reverse"%')->exists());
    }

    /** billing 在退款接口返回前已回调 market（退款已 SUCCESS）：market 不能把它改回 SUBMITTED 再记一遍金额 */
    public function test_refund_callback_before_response_counts_once(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70], ['list_price_cents' => 5000]);
        $no = $this->paidOrder([['sku_id' => $sid]]);
        $this->onRefundPosted = fn (array $x) => app(\App\Modules\Trade\Services\Orders::class)->onRefundResult((string) $x['idempotency_key'], (string) $x['refund_no'], 'REFUNDED');
        $c = $this->postJson('/api/v1/market/admin/compensations', ['order_no' => $no, 'lines' => [['line_no' => 1, 'amount_cents' => 3000]], 'reason' => '伙伴失联'], $this->admin(900))
            ->assertOk()->json('data');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$c['review_id']}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame(3000, (int) DB::table('mkt_order_lines')->where('order_no', $no)->value('refunded_cents'));
        $this->assertSame(3000, (int) DB::table('mkt_orders')->where('order_no', $no)->value('refunded_cents'));
        $r = DB::table('mkt_refunds')->where('refund_key', 'cp:'.$c['comp_no'])->first();
        $this->assertSame('SUCCESS', $r->status);
        $this->assertNotNull($r->billing_refund_no);
    }

    /** 托管无理由退：业务数据 > 20 行不退（MI data-volume）；≤ 20 行可退 */
    public function test_managed_no_reason_checks_data_volume(): void
    {
        [$pid, $sid] = $this->makeProduct(['install_mode' => 'MANAGED'], ['install_mode' => 'MANAGED', 'list_price_cents' => 6000]);
        $no = $this->paidOrder([['sku_id' => $sid]]);
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        DB::table('lic_licenses')->where('id', $line->license_id)->update(['mode' => 'MANAGED']);
        DB::table('lic_installations')->insert(['installation_id' => '77', 'license_id' => $line->license_id, 'company_id' => 5, 'product_id' => $pid, 'state' => 'ACTIVE', 'mode' => 'MANAGED',
            'installed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkt_order_lines')->where('id', $line->id)->update(['status' => 'DELIVERED', 'installed_at' => now(), 'delivered_at' => now()]);
        $this->dataVolume = ['total_rows' => 21, 'capped' => true, 'forms' => []];
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'MANAGED_NO_REASON', 'line_nos' => [1], 'reason' => 'x'], $this->gw(5))
            ->assertStatus(409)->assertJsonPath('code', 'AFTERSALE_NOT_ALLOWED');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/installations/77/data-volume?company_id=5&limit=21'));
        $this->dataVolume = ['total_rows' => 20, 'capped' => false, 'forms' => []];
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'MANAGED_NO_REASON', 'line_nos' => [1], 'reason' => 'x'], $this->gw(5))->assertOk();
    }
}
