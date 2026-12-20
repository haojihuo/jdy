<?php

namespace App\Modules\Core\Contracts;

use App\Support\MarketException;

/** MZ3：不接真实分账通道。MS2 也可在 Marketplace 模块交付同名实现并 bind 覆盖 */
final class NullSplitGateway implements SplitGateway
{
    public function split(array $instruction): array
    {
        throw MarketException::featureDisabled('marketplace');
    }
}
