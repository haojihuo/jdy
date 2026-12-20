<?php

namespace App\Modules\Promo;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Promo\Services\PromoEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

final class PromoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 整单退完 → 归还优惠券（部分退款不还）
        MarketEvents::on('trade.refund.result', static function (string $type, array $p): void {
            if (($p['status'] ?? '') !== 'SUCCESS') {
                return;
            }
            $o = DB::table('mkt_orders')->where('order_no', (string) ($p['order_no'] ?? ''))->first();
            if ($o !== null && ($o->status === 'REFUNDED' || ((int) $o->pay_cents > 0 && (int) $o->refunded_cents >= (int) $o->pay_cents))) {
                app(PromoEngine::class)->giveBack((string) $o->order_no);
            }
        });
    }
}
