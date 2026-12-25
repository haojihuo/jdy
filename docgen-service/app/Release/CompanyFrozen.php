<?php

namespace App\Release;

use App\Support\Billing\BillingClient;
use Jdy2\Release\CompanyHold;

/** 企业到期停用（契约 product/67 §8）。停用了返回原因；没停、共用包没装、问不到又没有上一次结果都是 null。 */
final class CompanyFrozen
{
    public static function why(int $companyId): ?string
    {
        if (! class_exists(CompanyHold::class)) {
            $load = dirname(__DIR__, 3).'/packages/jdy-release/load.php';
            if (! is_file($load)) {
                return null;
            }
            require_once $load;
        }
        $hold = CompanyHold::of($companyId, static fn (): ?array => app(BillingClient::class)->entitlements($companyId));

        return $hold === null ? null : CompanyHold::message($hold);
    }
}
