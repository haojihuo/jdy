<?php

namespace App\Release;

use App\Modules\Core\Services\BillingClient;
use Illuminate\Support\Facades\Cache;
use Jdy2\Release\CompanyHold;

/** 企业到期停用（契约 product/67 §8）：停用期间不自动扣款、不算扣款次数。问到的结果用 60 秒。 */
final class CompanyFrozen
{
    public static function why(int $companyId): ?string
    {
        if (! class_exists(CompanyHold::class)) {
            return null;    // 共用包由 ReleaseHoldsServiceProvider 加载；没装就当没有这回事
        }
        $hold = CompanyHold::of($companyId, static fn (): array => Cache::remember('market:hold:'.$companyId, 60,
            static fn (): array => ['data_hold' => app(BillingClient::class)->send('GET', '/entitlements/'.$companyId, $companyId)['data_hold'] ?? null]));

        return $hold === null ? null : '企业已冻结：'.CompanyHold::message($hold);
    }
}
