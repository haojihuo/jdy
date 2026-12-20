<?php

namespace App\Modules\Core\Contracts;

/** 默认闸门：只有平台企业能上架（自营）；伙伴一律 LISTING_FORBIDDEN NOT_WHITELISTED，等 MB 绑真实四道闸门 */
final class DefaultListingGate implements ListingGate
{
    public function check(int $companyId, int $userId, string $productType, string $action): array
    {
        if (in_array($companyId, (array) config('market.platform_company_ids', []), true)) {
            return ['ok' => true];
        }

        return ['ok' => false, 'code' => 'LISTING_FORBIDDEN', 'data' => ['reason' => 'NOT_WHITELISTED']];
    }
}
