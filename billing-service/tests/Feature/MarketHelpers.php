<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** 应用市场测试的公共小工具（product/15 MH） */
trait MarketHelpers
{
    protected function mh(int $userId = 0): array
    {
        return $this->internal(0, 'market-service') + ['X-User-Id' => (string) $userId];
    }

    /**
     * 建一张市场订单。默认两行：自营行 3000 + 伙伴 501 的经销行 7000。
     *
     * @param  list<array<string, mixed>>|null  $lines
     */
    protected function marketOrder(int $cid, string $mno, int $amount = 10000, ?array $lines = null, array $extra = []): TestResponse
    {
        $lines ??= [
            ['line_no' => 1, 'product_id' => 11, 'title' => '自营应用', 'alloc_cents' => 3000],
            ['line_no' => 2, 'product_id' => 12, 'title' => '伙伴应用', 'alloc_cents' => $amount - 3000, 'owner_partner_id' => 501, 'partner_company_id' => 7, 'commission_bp' => 2000],
        ];

        return $this->postJson('/api/v1/internal/billing/market/orders', [
            'company_id' => $cid, 'market_order_no' => $mno, 'amount_cents' => $amount, 'title' => '应用市场订单', 'lines' => $lines,
        ] + $extra, $this->mh());
    }

    protected function paidMarketOrder(int $cid, string $mno, int $cash = 10000, int $gift = 0, int $amount = 10000): string
    {
        $this->fund($cid, $cash, $gift);
        $no = $this->marketOrder($cid, $mno, $amount)->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => $gift > 0], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');

        return $no;
    }

    protected function line(string $orderNo, int $lineNo): object
    {
        return DB::table('market_order_lines')->where('order_no', $orderNo)->where('line_no', $lineNo)->first();
    }
}
