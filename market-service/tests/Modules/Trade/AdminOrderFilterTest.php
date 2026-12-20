<?php

namespace Tests\Modules\Trade;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MKI：平台订单列表按下单日期 from/to 过滤（含两端）；日期格式不对 422；非平台管理员 403 */
class AdminOrderFilterTest extends TestCase
{
    private function order(string $no, string $createdAt): void
    {
        DB::table('mkt_orders')->insert(['order_no' => $no, 'company_id' => 5, 'user_id' => 9, 'status' => 'PAID', 'title' => '测试', 'pay_cents' => 100,
            'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    public function test_from_to_filter(): void
    {
        $this->order('MO1', '2026-11-30 23:59:59');
        $this->order('MO2', '2026-12-01 00:00:00');
        $this->order('MO3', '2026-12-05 12:00:00');
        $this->order('MO4', '2026-12-06 00:00:01');

        $nos = fn (string $qs) => collect($this->getJson('/api/v1/market/admin/orders'.$qs, $this->admin())->assertOk()->json('data.items'))->pluck('order_no')->sort()->values()->all();
        $this->assertSame(['MO2', 'MO3'], $nos('?from=2026-12-01&to=2026-12-05'));
        $this->assertSame(['MO3', 'MO4'], $nos('?from=2026-12-02'));
        $this->assertSame(['MO1', 'MO2'], $nos('?to=2026-12-01'));
        $this->assertCount(4, $nos(''));
        $this->getJson('/api/v1/market/admin/orders?from=12/01/2026', $this->admin())->assertStatus(422);
        $this->getJson('/api/v1/market/admin/orders?from=2026-12-01', $this->gw(5))->assertStatus(403);
    }
}
