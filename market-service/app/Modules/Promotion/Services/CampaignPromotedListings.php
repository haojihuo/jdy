<?php

namespace App\Modules\Promotion\Services;

use App\Modules\Core\Contracts\PromotedListings;
use App\Modules\Core\Services\Features;

/** 契约 §4.2 PromotedListings 的 MS2 实现：paid_promotion 关着返回空（已付的活动不加权，前端也不标「推广」） */
final class CampaignPromotedListings implements PromotedListings
{
    public function __construct(private readonly Promotions $promotions, private readonly Features $features) {}

    public function boosts(array $productIds, string $placement): array
    {
        return $this->features->on('paid_promotion') ? $this->promotions->boosts($productIds, $placement) : [];
    }
}
