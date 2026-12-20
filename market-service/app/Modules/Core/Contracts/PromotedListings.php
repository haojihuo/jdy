<?php

namespace App\Modules\Core\Contracts;

/** 付费推广位加权（MS2 绑，MB 排序时调；加权 ≤ 15%、每页 ≤ 3）。返回 [product_id => boost(0~0.15)]。默认空 */
interface PromotedListings
{
    public function boosts(array $productIds, string $placement): array;
}
