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
        if (($sku['private_company_id'] ?? null) === null) {
            return;
        }
        $q = $this->quoteOf((int) $sku['id']);
        if ($q !== null && ($q->status !== 'ACCEPTED' || $q->order_no !== null)) {
            throw self::used($q);
        }
    }

    /**
     * 只认专属规格（private_company_id 不为空）上的报价。R18 / RT3：报价数据指向公开规格时，
     * 以前 lock / commit 也会占用它，结果所有企业都买不了这个公开规格，付款后还会把别人的报价标成已下单。
     */
    private function quoteOf(int $skuId): ?object
    {
        if ($skuId <= 0 || ! DB::table('mkt_skus')->where('id', $skuId)->whereNotNull('private_company_id')->exists()) {
            return null;
        }

        return DB::table('mkq_quotes')->where('private_sku_id', $skuId)->first();
    }

    private static function used(object $q): MarketException
    {
        $q = DB::table('mkq_quotes')->where('id', $q->id)->first() ?? $q;
        // R18 / RT3：不带报价号、订单号（出错时可能不是报价的主人在问）；买家在「我的订单」里能找到那张待付款的单子
        $msg = $q->status === 'ACCEPTED' && $q->order_no !== null
            ? '这份报价已用在一张还没付款的订单上，请到「我的订单」付款或取消那张订单'
            : '这份报价已经下过单了，需要再买请重新询价';

        return new MarketException('STATE_CONFLICT', $msg, 409, ['state' => 'QUOTE_ORDERED', 'allowed' => []]);
    }
}
