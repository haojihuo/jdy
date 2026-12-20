<?php

namespace App\Domain\Plans;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Support\PlatformCompany;
use RuntimeException;

/**
 * Resolve numeric plan quota limits for a company (service-to-service).
 */
class CompanyPlanQuotaLimitsService
{
    public function __construct(
        private readonly CompanySubscriptionService $subscriptions,
        private readonly RulesPlanClient $rulesPlans,
    ) {}

    /**
     * @param  list<string>  $keys
     * @return array{company_id: int, plan_id: int|null, limits: array<string, int>, unlimited: bool}
     *
     * @throws RuntimeException when plan / rules catalog cannot be resolved (fail closed)
     */
    public function limitsForCompany(int $companyId, array $keys): array
    {
        if ($companyId <= 0) {
            throw new RuntimeException('company_id is required');
        }

        $normalizedKeys = [];
        foreach ($keys as $key) {
            $k = trim((string) $key);
            if ($k !== '') {
                $normalizedKeys[] = $k;
            }
        }
        $normalizedKeys = array_values(array_unique($normalizedKeys));

        if (PlatformCompany::matches($companyId)) {
            $limits = [];
            foreach ($normalizedKeys as $key) {
                $limits[$key] = PHP_INT_MAX;
            }

            return [
                'company_id' => $companyId,
                'plan_id' => null,
                'limits' => $limits,
                'unlimited' => true,
            ];
        }

        $planId = $this->resolvePlanId($companyId);
        if ($planId <= 0) {
            throw new RuntimeException(
                "\u{4F01}\u{4E1A}\u{672A}\u{7ED1}\u{5B9A}\u{5957}\u{9910}\u{FF0C}\u{65E0}\u{6CD5}\u{6821}\u{9A8C}\u{6A21}\u{5757}\u{6743}\u{76CA}\u{9650}\u{989D}"
            );
        }

        if ($normalizedKeys === []) {
            return [
                'company_id' => $companyId,
                'plan_id' => $planId,
                'limits' => [],
                'unlimited' => false,
            ];
        }

        $quotas = $this->rulesPlans->planQuotas($planId, $normalizedKeys);
        if ($quotas === null) {
            throw new RuntimeException(
                "\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{6743}\u{76CA}\u{914D}\u{7F6E}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}"
            );
        }

        return [
            'company_id' => $companyId,
            'plan_id' => $planId,
            'limits' => $quotas,
            'unlimited' => false,
        ];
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
}
