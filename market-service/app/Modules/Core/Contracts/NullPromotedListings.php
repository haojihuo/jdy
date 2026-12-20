<?php

namespace App\Modules\Core\Contracts;

final class NullPromotedListings implements PromotedListings
{
    public function boosts(array $productIds, string $placement): array
    {
        return [];
    }
}
