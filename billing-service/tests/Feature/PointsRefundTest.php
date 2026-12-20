<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 复测 L10：点数包订单退款收回没用的点（OrderRefundService，S13-5 订单退款上线后才有；开发服现在还没有这个类，先不部署这条用例）。
 */
class PointsRefundTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['points.enabled' => true]);
    }

    private function available(int $cid): int
    {
        return (int) $this->getJson('/api/v1/internal/billing/entitlements/'.$cid, $this->internal($cid))->json('data.meters.points.available');
    }

    public function test_retest_l10_refunding_a_points_pack_takes_back_unused_points(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->fund(5, 20000);
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'PACK', 'sku_code' => 'PACK_PTS_2000'], $this->gw(5))->assertOk();
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw(5))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $svc = app(\App\Billing\OrderRefundService::class);
        // 退一半钱（9000 分 / 18000 分）：收回 1000 点
        $f = $svc->request(5, $no, 9000, '测试', 900, false);
        $svc->approve($f, 901, null, fn () => null);
        $this->assertSame(1100, $this->available(5));
        $this->assertSame(-1000.0, (float) DB::table('point_events')->where('company_id', 5)->where('kind', 'REFUND')->value('points'));
    }

}
