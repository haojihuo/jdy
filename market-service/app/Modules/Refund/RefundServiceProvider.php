<?php

namespace App\Modules\Refund;

use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Refund\Services\RefundSwitches;
use App\Modules\Refund\Services\SpecialRefunds;
use Illuminate\Support\ServiceProvider;

final class RefundServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        MarketEvents::on('trade.refund.result', [SpecialRefunds::class, 'onRefundResult']);
        MarketEvents::on('core.dual_review.rejected', [SpecialRefunds::class, 'onReviewClosed']);
        MarketEvents::on('core.dual_review.closed', [SpecialRefunds::class, 'onReviewClosed']);
        DualReview::executor('REFUND_SPECIAL', static fn (array $p, object $req) => app(SpecialRefunds::class)->execute((int) $p['special_id'], (int) $req->reviewer_id), ['recheck' => true]);
        DualReview::executor('REFUND_SWITCH', static fn (array $p, object $req) => RefundSwitches::apply((string) $p['category'], (bool) $p['from'], (bool) $p['to']), ['recheck' => true]);
    }
}
