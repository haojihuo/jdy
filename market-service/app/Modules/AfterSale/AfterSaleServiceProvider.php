<?php

namespace App\Modules\AfterSale;

use App\Modules\AfterSale\Services\AfterSales;
use App\Modules\AfterSale\Services\Compensations;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MarketEvents;
use Illuminate\Support\ServiceProvider;

final class AfterSaleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        MarketEvents::on('trade.refund.result', [AfterSales::class, 'onRefundResult']);
        MarketEvents::on('trade.refund.result', [Compensations::class, 'onRefundResult']);
        MarketEvents::on('core.dual_review.rejected', [Compensations::class, 'onReviewRejected']);
        DualReview::executor('COMPENSATION', static fn (array $p, object $req) => app(Compensations::class)->execute((int) $p['compensation_id'], (int) $req->reviewer_id));
    }
}
