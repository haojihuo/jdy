<?php

namespace App\Modules\Core\Contracts;

/** 撮合制分账通道（MZ3）。本轮只有 NullSplitGateway（调用即 FEATURE_DISABLED {feature:'marketplace'}），MS2 可覆盖绑定 */
interface SplitGateway
{
    public function split(array $instruction): array;
}
