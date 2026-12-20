<?php

namespace App\Domain\SystemApps;

use App\Domain\Companies\CompanySubscriptionService;
use App\Domain\Plans\RulesPlanClient;
use App\Models\Company;
use App\Models\Tenant\SystemApp;
use App\Support\PlatformCompany;
use RuntimeException;

/**
 * Enforce plan quota max_cube_systems against tenant system_apps count on create.
 * Platform company (PLATFORM_COMPANY_ID) is exempt.
 */
class CompanyCubeSystemQuotaService
{
    private const QUOTA_KEY = 'max_cube_systems';

    public function __construct(
        private readonly CompanySubscriptionService $subscriptions,
        private readonly RulesPlanClient $rulesPlans,
    ) {}

    /**
     * Assert the company may create one more CUBE system app.
     *
     * @throws CubeSystemQuotaExceededException
     * @throws RuntimeException when plan / rules catalog cannot be resolved (fail closed)
     */
    public function assertCanCreateSystemApp(int $companyId): void
    {
        if (PlatformCompany::matches($companyId)) {
            return;
        }

        // jdy2-billing: cube system quota —— 先按 billing 权益判；billing 不可用时继续走下面的套餐判断
        if (\App\Jdy2Billing\CubeSystemQuota::allows($companyId)) {
            return;
        }

        $planId = $this->resolvePlanId($companyId);
        if ($planId <= 0) {
            throw new RuntimeException(
                "\u{4F01}\u{4E1A}\u{672A}\u{7ED1}\u{5B9A}\u{5957}\u{9910}\u{FF0C}\u{65E0}\u{6CD5}\u{6821}\u{9A8C}\u{7CFB}\u{7EDF}\u{5361}\u{7247}\u{6743}\u{76CA}\u{9650}\u{989D}"
            );
        }

        $quotas = $this->rulesPlans->planQuotas($planId, [self::QUOTA_KEY]);
        if ($quotas === null) {
            throw new RuntimeException(
                "\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{7CFB}\u{7EDF}\u{5361}\u{7247}\u{6743}\u{76CA}\u{914D}\u{7F6E}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}"
            );
        }

        $limit = max(0, (int) ($quotas[self::QUOTA_KEY] ?? 0));
        $used = $this->countSystemApps();

        if ($used >= $limit) {
            throw new CubeSystemQuotaExceededException(
                $used,
                $limit,
                sprintf(
                    "\u{7CFB}\u{7EDF}\u{6570}\u{91CF}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}%d\u{4E2A}\u{FF09}\u{FF0C}\u{8BF7}\u{5220}\u{9664}\u{73B0}\u{6709}\u{7CFB}\u{7EDF}\u{6216}\u{5347}\u{7EA7}\u{5957}\u{9910}",
                    $limit
                )
            );
        }
    }

    private function resolvePlanId(int $companyId): int
    {
        $current = $this->subscriptions->getCurrent($companyId);
        if ($current !== null && (int) $current->plan_id > 0) {
            return (int) $current->plan_id;
        }

        /** @var Company|null $company */
        $company = Company::query()->find($companyId);

        return (int) ($company?->plan_id ?? 0);
    }

    private function countSystemApps(): int
    {
        return (int) SystemApp::query()->lockForUpdate()->count();
    }
}
