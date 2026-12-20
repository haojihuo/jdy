<?php

namespace App\Modules\Promotion;

use App\Modules\Core\Contracts\PromotedListings;
use App\Modules\Core\Services\DualReview;
use App\Modules\Promotion\Services\CampaignPromotedListings;
use App\Modules\Promotion\Services\Promotions;
use Illuminate\Support\ServiceProvider;

final class PromotionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 覆盖 Core 的 NullPromotedListings（契约 §4.2）
        $this->app->bind(PromotedListings::class, CampaignPromotedListings::class);
    }

    public function boot(): void
    {
        DualReview::executor('MS2_PROMO_REJECT', static function (array $p, object $req) {
            $svc = app(Promotions::class);

            return $svc->rejectAndRefund($svc->byNo((string) $p['campaign_no']), (int) $req->requested_by, (int) $req->reviewer_id, (string) $req->reason);
        });
    }
}
