<?php

namespace App\Modules\Marketplace\Contracts;

use App\Modules\Core\Contracts\SplitGateway;
use App\Support\MarketException;

/** 契约 §4.2：MS2 只交付 NullSplitGateway——本轮不接真实分账通道，任何分账指令都 FEATURE_DISABLED {feature:'marketplace'}（开关开着也一样） */
final class NullSplitGateway implements SplitGateway
{
    public function split(array $instruction): array
    {
        throw MarketException::featureDisabled('marketplace');
    }
}
