<?php

namespace App\Domain\Org;

use App\Domain\Companies\CompanySubscriptionService;
use App\Domain\Plans\RulesPlanClient;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Support\PlatformCompany;
use RuntimeException;

/**
 * Enforce plan seat quotas (max_super_admins / max_admins / max_employees)
 * against tenant iam_user role counts when creating or changing members.
 * Platform company (PLATFORM_COMPANY_ID) is exempt.
 */
class CompanyRoleQuotaService
{
    /** @var array<string, string> */
    private const ROLE_TO_QUOTA_KEY = [
        IamUser::PERMISSION_SUPER_ADMIN => 'max_super_admins',
        IamUser::PERMISSION_ADMIN => 'max_admins',
        IamUser::PERMISSION_EMPLOYEE => 'max_employees',
    ];

    /** @var array<string, string> */
    private const ROLE_LABELS = [
        IamUser::PERMISSION_SUPER_ADMIN => "\u{8D85}\u{7EA7}\u{7BA1}\u{7406}\u{5458}",
        IamUser::PERMISSION_ADMIN => "\u{7BA1}\u{7406}\u{5458}",
        IamUser::PERMISSION_EMPLOYEE => "\u{5458}\u{5DE5}",
    ];

    public function __construct(
        private readonly CompanySubscriptionService $subscriptions,
        private readonly RulesPlanClient $rulesPlans,
    ) {}

    /**
     * Assert the company may occupy one more seat for $permissionLevel.
     *
     * @param  int|null  $excludeIamUserId  When updating an existing member, exclude them from the used count
     *                                      if they already hold the target role (no net seat gain).
     *
     * @throws OrgMemberQuotaExceededException
     * @throws RuntimeException when plan / rules catalog cannot be resolved (fail closed)
     */
    public function assertCanOccupyRole(
        int $companyId,
        string $permissionLevel,
        ?int $excludeIamUserId = null
    ): void {
        if (! isset(self::ROLE_TO_QUOTA_KEY[$permissionLevel])) {
            throw new OrgMemberConflictException("\u{89D2}\u{8272}\u{6743}\u{9650}\u{65E0}\u{6548}");
        }

        if (PlatformCompany::matches($companyId)) {
            return;
        }

        // jdy2-billing: seat quota —— 先按 billing 权益判（冻结成员不计）；billing 不可用时返回 false，继续走下面的套餐判断
        if (\App\Jdy2Billing\SeatQuota::allows($companyId, $permissionLevel, $excludeIamUserId)) {
            return;
        }

        $planId = $this->resolvePlanId($companyId);
        if ($planId <= 0) {
            throw new RuntimeException("\u{4F01}\u{4E1A}\u{672A}\u{7ED1}\u{5B9A}\u{5957}\u{9910}\u{FF0C}\u{65E0}\u{6CD5}\u{6821}\u{9A8C}\u{4EBA}\u{5458}\u{6743}\u{76CA}\u{9650}\u{989D}");
        }

        $quotas = $this->rulesPlans->planRoleQuotas($planId);
        if ($quotas === null) {
            throw new RuntimeException("\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{4EBA}\u{5458}\u{6743}\u{76CA}\u{914D}\u{7F6E}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}");
        }

        $quotaKey = self::ROLE_TO_QUOTA_KEY[$permissionLevel];
        $limit = max(0, (int) ($quotas[$quotaKey] ?? 0));
        $used = $this->countRoleSeats($companyId, $permissionLevel, $excludeIamUserId);

        if ($used >= $limit) {
            throw new OrgMemberQuotaExceededException(
                $permissionLevel,
                $used,
                $limit,
                $this->exceededRoleMessage($permissionLevel, $limit)
            );
        }
    }

    /**
     * Seats still available for one role. Null means the platform company is exempt.
     * Call inside the member-write transaction so the row lock covers the insert.
     *
     * @return array{remaining: int, limit: int}|null
     */
    public function importSeatBudget(int $companyId, string $permissionLevel): ?array
    {
        if (! isset(self::ROLE_TO_QUOTA_KEY[$permissionLevel])) {
            throw new OrgMemberConflictException("\u{89D2}\u{8272}\u{6743}\u{9650}\u{65E0}\u{6548}");
        }

        if (PlatformCompany::matches($companyId)) {
            return null;
        }

        // jdy2-billing: seat budget —— false = billing 不可用，走下面的套餐判断
        $jdy2Budget = \App\Jdy2Billing\SeatQuota::budget($companyId, $permissionLevel);
        if ($jdy2Budget !== false) {
            return $jdy2Budget;
        }

        $planId = $this->resolvePlanId($companyId);
        if ($planId <= 0) {
            throw new RuntimeException("\u{4F01}\u{4E1A}\u{672A}\u{7ED1}\u{5B9A}\u{5957}\u{9910}\u{FF0C}\u{65E0}\u{6CD5}\u{6821}\u{9A8C}\u{4EBA}\u{5458}\u{6743}\u{76CA}\u{9650}\u{989D}");
        }

        $quotas = $this->rulesPlans->planRoleQuotas($planId);
        if ($quotas === null) {
            throw new RuntimeException("\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{4EBA}\u{5458}\u{6743}\u{76CA}\u{914D}\u{7F6E}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}");
        }

        $quotaKey = self::ROLE_TO_QUOTA_KEY[$permissionLevel];
        $limit = max(0, (int) ($quotas[$quotaKey] ?? 0));
        $used = $this->countRoleSeats($companyId, $permissionLevel, null);

        return [
            'remaining' => max(0, $limit - $used),
            'limit' => $limit,
        ];
    }

    public function exceededRoleMessage(string $permissionLevel, int $limit): string
    {
        $label = self::ROLE_LABELS[$permissionLevel] ?? $permissionLevel;

        return sprintf(
            "%s\u{4EBA}\u{6570}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}%d\u{4EBA}\u{FF09}\u{FF0C}\u{8BF7}\u{8C03}\u{6574}\u{73B0}\u{6709}\u{6210}\u{5458}\u{89D2}\u{8272}\u{6216}\u{5347}\u{7EA7}\u{5957}\u{9910}",
            $label,
            $limit
        );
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

    private function countRoleSeats(int $companyId, string $permissionLevel, ?int $excludeIamUserId): int
    {
        $query = IamUser::query()
            ->where('company_id', $companyId)
            ->where('permission_level', $permissionLevel);

        if ($excludeIamUserId !== null && $excludeIamUserId > 0) {
            $query->where('id', '!=', $excludeIamUserId);
        }

        // Soft-deleted members are excluded by default (SoftDeletes).
        // Frozen platform status still occupies a seat while iam_user exists.
        return (int) $query->lockForUpdate()->count();
    }
}
