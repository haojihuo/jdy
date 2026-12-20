<?php

namespace App\Modules\Core\Contracts;

/** 上架闸门（契约 §4.2；M2 §1.1 四道闸门）。返回 {ok, code?, data?}。默认 DefaultListingGate 只放行平台企业；MB 绑定真实实现 */
interface ListingGate
{
    public function check(int $companyId, int $userId, string $productType, string $action): array;
}
