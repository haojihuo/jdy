<?php

namespace App\Modules\Core\Contracts;

use App\Support\MarketException;

final class NullSellerWhitelist implements SellerWhitelist
{
    public function contains(int $subjectId): bool
    {
        return false;
    }

    public function add(int $subjectId, string $source, int $operatorId): void
    {
        throw new MarketException('UPSTREAM_NOT_SUPPORTED', '白名单功能还没有接入（MB 交付后可用）', 501, ['service' => 'market.listing']);
    }
}
