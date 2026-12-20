<?php

namespace App\Services\Plan;

use App\Models\DfFlow;

/**
 * Enforce plan quota data_factory_cards against df_flows count on create/copy.
 */
class DataFactoryCardQuotaService
{
    private const QUOTA_KEY = 'data_factory_cards';

    public function __construct(
        private readonly CompanyPlanQuotaClient $companyQuotas,
    ) {}

    /**
     * Read-only usage snapshot for UI pre-checks (list "??" / copy).
     *
     * @return array{used: int, limit: int, can_create: bool, unlimited: bool, message: string|null}
     *
     * @throws PlanQuotaUnavailableException when company/rules catalog cannot be resolved (fail closed)
     */
    public function usage(int $companyId): array
    {
        // jdy2-billing: card usage —— 上限改读 billing 权益；null = billing 不可用，走下面的上游逻辑
        $jdy2Usage = \App\Jdy2Billing\DataFactoryQuota::cardUsage($companyId);
        if ($jdy2Usage !== null) {
            return $jdy2Usage;
        }

        if ($companyId <= 0) {
            throw new PlanQuotaUnavailableException(
                "\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{6570}\u{636E}\u{5DE5}\u{5382}\u{6743}\u{76CA}\u{914D}\u{7F6E}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}"
            );
        }

        $payload = $this->companyQuotas->planQuotaLimits($companyId, [self::QUOTA_KEY]);
        if ($payload === null) {
            throw new PlanQuotaUnavailableException(
                "\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{6570}\u{636E}\u{5DE5}\u{5382}\u{6743}\u{76CA}\u{914D}\u{7F6E}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}"
            );
        }

        $used = $this->countCards($companyId, lock: false);

        if (! empty($payload['unlimited'])) {
            return [
                'used' => $used,
                'limit' => PHP_INT_MAX,
                'can_create' => true,
                'unlimited' => true,
                'message' => null,
            ];
        }

        $limit = max(0, (int) ($payload['limits'][self::QUOTA_KEY] ?? 0));
        $canCreate = $used < $limit;
        $message = $canCreate
            ? null
            : sprintf(
                "\u{6570}\u{636E}\u{6D41}\u{6570}\u{91CF}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}%d\u{4E2A}\u{FF09}\u{FF0C}\u{8BF7}\u{5220}\u{9664}\u{73B0}\u{6709}\u{6570}\u{636E}\u{6D41}\u{6216}\u{5347}\u{7EA7}\u{5957}\u{9910}",
                $limit
            );

        return [
            'used' => $used,
            'limit' => $limit,
            'can_create' => $canCreate,
            'unlimited' => false,
            'message' => $message,
        ];
    }

    /**
     * Assert the company may create one more data factory flow card.
     *
     * Skips when $companyId is null/0 (legacy service calls / unit tests without tenant).
     *
     * @throws DataFactoryCardQuotaExceededException
     * @throws PlanQuotaUnavailableException when company/rules catalog cannot be resolved (fail closed)
     */
    public function assertCanCreateCard(?int $companyId): void
    {
        if ($companyId === null || $companyId <= 0) {
            return;
        }

        // jdy2-billing: card quota —— 先按 billing 权益判；billing 不可用时继续走下面的上游逻辑
        if (\App\Jdy2Billing\DataFactoryQuota::allowsNewCard($companyId)) {
            return;
        }

        $usage = $this->usageWithLock($companyId);
        if ($usage['can_create']) {
            return;
        }

        throw new DataFactoryCardQuotaExceededException(
            $usage['used'],
            $usage['limit'],
            (string) ($usage['message'] ?? sprintf(
                "\u{6570}\u{636E}\u{6D41}\u{6570}\u{91CF}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}%d\u{4E2A}\u{FF09}\u{FF0C}\u{8BF7}\u{5220}\u{9664}\u{73B0}\u{6709}\u{6570}\u{636E}\u{6D41}\u{6216}\u{5347}\u{7EA7}\u{5957}\u{9910}",
                $usage['limit']
            ))
        );
    }

    /**
     * @return array{used: int, limit: int, can_create: bool, unlimited: bool, message: string|null}
     */
    private function usageWithLock(int $companyId): array
    {
        $payload = $this->companyQuotas->planQuotaLimits($companyId, [self::QUOTA_KEY]);
        if ($payload === null) {
            throw new PlanQuotaUnavailableException(
                "\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{6570}\u{636E}\u{5DE5}\u{5382}\u{6743}\u{76CA}\u{914D}\u{7F6E}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}"
            );
        }

        $used = $this->countCards($companyId, lock: true);

        if (! empty($payload['unlimited'])) {
            return [
                'used' => $used,
                'limit' => PHP_INT_MAX,
                'can_create' => true,
                'unlimited' => true,
                'message' => null,
            ];
        }

        $limit = max(0, (int) ($payload['limits'][self::QUOTA_KEY] ?? 0));
        $canCreate = $used < $limit;

        return [
            'used' => $used,
            'limit' => $limit,
            'can_create' => $canCreate,
            'unlimited' => false,
            'message' => $canCreate
                ? null
                : sprintf(
                    "\u{6570}\u{636E}\u{6D41}\u{6570}\u{91CF}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}%d\u{4E2A}\u{FF09}\u{FF0C}\u{8BF7}\u{5220}\u{9664}\u{73B0}\u{6709}\u{6570}\u{636E}\u{6D41}\u{6216}\u{5347}\u{7EA7}\u{5957}\u{9910}",
                    $limit
                ),
        ];
    }

    private function countCards(int $companyId, bool $lock): int
    {
        $query = DfFlow::query()->where('company_id', $companyId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return (int) $query->count();
    }
}
