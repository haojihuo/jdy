<?php

namespace App\Modules\Promo\Services;

use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 专属报价（Quote 生成的专属 SKU）一份只能成交一次。跟着 PromoEngine 的 lock / commit / release 走：
 * 下单时占用（同一事务、条件更新，两张确认单同时提交只有一单成功）→ 付款后标「已下单」→ 没付款关单则放开，有效期内还能再下。
 */
final class DealLocks
{
    public function lock(string $orderNo, array $lines): void
    {
        foreach ($lines as $l) {
            $q = $this->quoteOf((int) $l['sku_id']);
            if ($q === null) {
                continue;
            }
            $n = DB::table('mkq_quotes')->where('id', $q->id)->where('status', 'ACCEPTED')->whereNull('order_no')->update(['order_no' => $orderNo, 'updated_at' => now()]);
            if ($n !== 1) {
                throw self::used($q);
            }
        }
    }

    public function commit(string $orderNo): void
    {
        foreach (DB::table('mkt_order_lines')->where('order_no', $orderNo)->pluck('sku_id') as $sku) {
            $q = $this->quoteOf((int) $sku);
            if ($q === null || ($q->order_no !== null && $q->order_no !== $orderNo)) {
                continue;
            }
            DB::table('mkq_quotes')->where('id', $q->id)->where('status', 'ACCEPTED')->update(['status' => 'ORDERED', 'order_no' => $orderNo, 'updated_at' => now()]);
            DB::table('mkq_requests')->where('id', $q->request_id)->whereIn('status', ['ACCEPTED', 'EXPIRED'])->update(['status' => 'ORDERED', 'updated_at' => now()]);
        }
    }

    public function release(string $orderNo): void
    {
        DB::table('mkq_quotes')->where('order_no', $orderNo)->where('status', 'ACCEPTED')->update(['order_no' => null, 'updated_at' => now()]);
    }

    /** 确认订单时先查一次，早点告诉买家（真正的占用在 lock） */
    public function assertFree(array $sku): void
    {
        if ($sku['private_company_id'] === null) {
            return;
        }
        $q = $this->quoteOf((int) $sku['id']);
        if ($q !== null && ($q->status !== 'ACCEPTED' || $q->order_no !== null)) {
            throw self::used($q);
        }
    }

    private function quoteOf(int $skuId): ?object
    {
        return $skuId > 0 ? DB::table('mkq_quotes')->where('private_sku_id', $skuId)->first() : null;
    }

    private static function used(object $q): MarketException
    {
        $q = DB::table('mkq_quotes')->where('id', $q->id)->first() ?? $q;
        $msg = $q->status === 'ACCEPTED' && $q->order_no !== null
            ? '这份报价已用在订单 '.$q->order_no.' 上，请先付款或取消那张订单'
            : '这份报价已经下过单了，需要再买请重新询价';

        return new MarketException('STATE_CONFLICT', $msg, 409, ['state' => 'QUOTE_ORDERED', 'allowed' => [], 'quote_no' => $q->quote_no,
            'order_no' => $q->order_no]);
    }
}
