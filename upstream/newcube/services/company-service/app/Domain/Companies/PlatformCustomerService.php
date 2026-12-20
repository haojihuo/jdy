<?php

namespace App\Domain\Companies;

use App\Domain\CompanyCert\CompanyCertService;
use App\Domain\CompanyCert\CompanyCertStatusResolver;
use App\Models\Company;
use App\Models\CompanyCertApplication;
use App\Models\CompanyCertProfile;
use App\Models\CompanyContract;
use App\Models\CompanyFollowUp;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use App\Support\PlatformCompany;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Platform customer-manage (company + current subscription).
 * Tabs count by plan_id; list filters; changePlan dual-writes companies.plan_id.
 * Paid plan changes auto-create company_contracts (source=plan_change_auto).
 */
class PlatformCustomerService
{
    public function __construct(
        private readonly CompanySubscriptionService $subscriptions,
        private readonly CompanyCertStatusResolver $certStatus,
        private readonly CompanyInfoService $companies,
        private readonly CompanyOrgSummaryResolver $orgSummaries,
        private readonly CompanyCertService $companyCert,
        private readonly CompanyContractService $contracts,
        private readonly CompanyFollowUpService $followUps,
    ) {}

    /**
     * Resolve only company names needed by platform task search.
     *
     * @param  list<int>  $companyIds
     * @return array{items: list<array{company_id: int, company_name: string}>, keyword_matched: bool}
     */
    public function resolveNames(array $companyIds, ?string $keyword = null): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $companyIds),
            static fn (int $id): bool => $id > 0,
        )));

        $items = [];
        if ($ids !== []) {
            $items = $this->baseCompanyQuery()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->get(['id', 'name'])
                ->map(static fn (Company $company): array => [
                    'company_id' => (int) $company->id,
                    'company_name' => (string) ($company->name ?? ''),
                ])
                ->values()
                ->all();
        }

        $keyword = trim((string) $keyword);
        $keywordMatched = $keyword !== ''
            && $this->baseCompanyQuery()
                ->where('name', 'like', '%'.$keyword.'%')
                ->exists();

        return [
            'items' => $items,
            'keyword_matched' => $keywordMatched,
        ];
    }

    /**
     * @return array{
     *     total_companies: int,
     *     plan_counts: array<int, int>,
     *     subscription_status_counts: array{active: int, grace: int, expired: int, frozen: int, other: int},
     *     portrait_filled_count: int
     * }
     */
    public function planCounts(): array
    {
        $platformId = PlatformCompany::configuredId();

        $totalQuery = Company::query();
        if ($platformId > 0) {
            $totalQuery->where('id', '!=', $platformId);
        }

        $planCounts = $this->subscriptions->countCompaniesGroupedByPlan();
        if ($platformId > 0) {
            // Defensive: never count platform even if a rogue current row exists.
            $platformCurrent = $this->subscriptions->getCurrent($platformId);
            if ($platformCurrent !== null) {
                $pid = (int) $platformCurrent->plan_id;
                if (isset($planCounts[$pid]) && $planCounts[$pid] > 0) {
                    $planCounts[$pid]--;
                    if ($planCounts[$pid] <= 0) {
                        unset($planCounts[$pid]);
                    }
                }
            }
        }

        return [
            'total_companies' => (int) $totalQuery->count(),
            'plan_counts' => $planCounts,
            'subscription_status_counts' => $this->subscriptionStatusCounts($platformId),
            'portrait_filled_count' => $this->portraitFilledCount($platformId),
        ];
    }

    /**
     * Companies with non-empty customer_portrait in company_follow_ups.
     */
    private function portraitFilledCount(int $platformId): int
    {
        $query = CompanyFollowUp::query()
            ->whereNotNull('customer_portrait')
            ->where('customer_portrait', '!=', '');

        if ($platformId > 0) {
            $query->where('company_id', '!=', $platformId);
        }

        return (int) $query->count();
    }

    /**
     * @param  array{
     *     plan_id?: int|null,
     *     keyword?: string|null,
     *     subscription_status?: string|null,
     *     status?: string|null,
     *     page?: int,
     *     limit?: int
     * }  $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     page: int,
     *     limit: int,
     *     total: int
     * }
     */
    public function list(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 20)));
        $planId = isset($filters['plan_id']) ? (int) $filters['plan_id'] : null;
        $keyword = isset($filters['keyword']) ? trim((string) $filters['keyword']) : '';
        $subscriptionStatus = isset($filters['subscription_status'])
            ? trim((string) $filters['subscription_status'])
            : '';

        $companyStatus = isset($filters['status']) ? trim((string) $filters['status']) : '';

        $query = $this->baseCompanyQuery();

        if ($companyStatus !== '') {
            $query->where('status', $companyStatus);
        }

        if ($keyword !== '') {
            $like = '%'.$keyword.'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('contact', 'like', $like);
            });
        }

        if ($planId !== null && $planId > 0) {
            $companyIds = CompanySubscription::query()
                ->where('is_current', 1)
                ->where('plan_id', $planId)
                ->pluck('company_id')
                ->map(static fn ($id) => (int) $id)
                ->all();
            $query->whereIn('id', $companyIds !== [] ? $companyIds : [0]);
        }

        if ($subscriptionStatus !== '') {
            $companyIds = CompanySubscription::query()
                ->where('is_current', 1)
                ->where('status', $subscriptionStatus)
                ->pluck('company_id')
                ->map(static fn ($id) => (int) $id)
                ->all();
            $query->whereIn('id', $companyIds !== [] ? $companyIds : [0]);
        }

        /** @var LengthAwarePaginator<int, Company> $paginator */
        $paginator = $query->orderByDesc('id')->paginate($limit, ['*'], 'page', $page);

        $companies = Collection::make($paginator->items());
        $ids = $companies->pluck('id')->map(static fn ($id) => (int) $id)->all();

        $subsByCompany = CompanySubscription::query()
            ->whereIn('company_id', $ids !== [] ? $ids : [0])
            ->where('is_current', 1)
            ->get()
            ->keyBy(static fn (CompanySubscription $row) => (int) $row->company_id);

        $certByCompany = $this->resolveCertStatuses($ids);
        $orgByCompany = $this->orgSummaries->resolveForCompanies($companies);
        $contractsByCompany = $this->contracts->latestActiveByCompanyIds($ids);
        $followUpsByCompany = $this->followUps->byCompanyIds($ids);

        $items = [];
        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            /** @var CompanySubscription|null $sub */
            $sub = $subsByCompany->get($companyId);
            /** @var CompanyContract|null $contract */
            $contract = $contractsByCompany[$companyId] ?? null;
            $followUp = $followUpsByCompany[$companyId] ?? [
                'customer_portrait' => null,
                'followers' => [],
            ];
            $items[] = $this->toListItem(
                $company,
                $sub,
                $certByCompany[$companyId] ?? CompanyCertStatusResolver::CERT_UNCERTIFIED,
                $orgByCompany[$companyId] ?? [
                    'super_admin_name' => null,
                    'admin_count' => 0,
                    'employee_count' => 0,
                ],
                $contract,
                $followUp
            );
        }

        return [
            'items' => $items,
            'page' => $paginator->currentPage(),
            'limit' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * Manual plan change for platform customer-manage.
     * Dual-writes companies.plan_id (transition period).
     * When charge_mode=paid, auto-creates an active company_contracts row.
     *
     * @param  array{
     *     plan_id: int,
     *     plan_code?: string|null,
     *     plan_name?: string|null,
     *     default_days?: int,
     *     grace_days?: int,
     *     charge_mode?: string|null,
     *     payment_status?: string|null,
     *     started_at?: string|null,
     *     expires_at?: string|null,
     *     grace_ends_at?: string|null,
     *     remark?: string|null,
     *     operator_user_id?: int|null,
     *     operator_name?: string|null,
     *     certification_scope?: string|null
     * }  $input
     * @return array{
     *     company_id: int,
     *     plan_id: int,
     *     subscription: array<string, mixed>,
     *     contract: array<string, mixed>|null
     * }
     */
    public function changePlan(int $companyId, array $input): array
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException(__('api.missing_company_id'));
        }
        if (PlatformCompany::matches($companyId)) {
            throw new InvalidArgumentException('platform company cannot change plan');
        }

        $company = $this->companies->getById($companyId);
        if ($company === null) {
            throw new InvalidArgumentException(__('api.company_not_found'));
        }

        $planId = (int) ($input['plan_id'] ?? 0);
        if ($planId <= 0) {
            throw new InvalidArgumentException('plan_id is required');
        }

        $operatorUserId = isset($input['operator_user_id']) ? (int) $input['operator_user_id'] : null;
        if ($operatorUserId !== null && $operatorUserId <= 0) {
            $operatorUserId = null;
        }
        $operatorName = isset($input['operator_name']) ? trim((string) $input['operator_name']) : null;
        if ($operatorName === '') {
            $operatorName = null;
        }
        $remark = isset($input['remark']) ? trim((string) $input['remark']) : null;
        if ($remark === '') {
            $remark = null;
        }

        $current = $this->subscriptions->getCurrent($companyId);
        if ($current !== null && (int) $current->plan_id === $planId) {
            // Same plan: allow customer-type / payment-status / remark-only updates via change log.
            if ($remark === null) {
                throw new InvalidArgumentException('company already on this plan');
            }

            $this->subscriptions->recordMetaChange($companyId, $operatorUserId, $remark, $operatorName);

            return [
                'company_id' => $companyId,
                'plan_id' => $planId,
                'subscription' => $this->serializeSubscription($current->refresh()),
                'contract' => null,
            ];
        }

        $this->assertPlanCertificationScope($companyId, $input['certification_scope'] ?? null);

        $snapshot = [
            'plan_id' => $planId,
            'plan_code' => $input['plan_code'] ?? null,
            'plan_name' => $input['plan_name'] ?? null,
            'default_days' => (int) ($input['default_days'] ?? 0),
            'grace_days' => (int) ($input['grace_days'] ?? 0),
            'charge_mode' => $input['charge_mode'] ?? null,
        ];
        foreach (['started_at', 'expires_at', 'grace_ends_at'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null && $input[$key] !== '') {
                $snapshot[$key] = $input[$key];
            }
        }

        $row = $this->subscriptions->changePlan(
            $companyId,
            $snapshot,
            CompanySubscription::SOURCE_MANUAL_CHANGE,
            $operatorUserId,
            $remark,
            $operatorName
        );

        $this->companies->update($company, ['plan_id' => $planId]);

        $contract = null;
        $chargeMode = isset($input['charge_mode']) ? trim((string) $input['charge_mode']) : '';
        if ($chargeMode === 'paid') {
            $contract = $this->contracts->createFromPlanChange($companyId, [
                'plan_id' => $planId,
                'plan_name' => $row->plan_name ?? ($input['plan_name'] ?? null),
                'started_at' => $row->started_at !== null ? $row->started_at->toDateString() : null,
                'expires_at' => $row->expires_at !== null ? $row->expires_at->toDateString() : null,
                'payment_status' => $input['payment_status'] ?? null,
                'operator_user_id' => $operatorUserId,
                'remark' => $remark,
            ]);
        }

        return [
            'company_id' => $companyId,
            'plan_id' => $planId,
            'subscription' => $this->serializeSubscription($row),
            'contract' => $contract,
        ];
    }

    /**
     * Extend or shorten current subscription period.
     *
     * @param  array{
     *     expires_at: string,
     *     grace_ends_at?: string|null,
     *     remark?: string|null,
     *     adjust_reason?: string|null,
     *     operator_user_id?: int|null,
     *     operator_name?: string|null
     * }  $input
     * @return array{company_id: int, subscription: array<string, mixed>}
     */
    public function extendPeriod(int $companyId, array $input): array
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException(__('api.missing_company_id'));
        }
        if (PlatformCompany::matches($companyId)) {
            throw new InvalidArgumentException('platform company cannot extend period');
        }

        $company = $this->companies->getById($companyId);
        if ($company === null) {
            throw new InvalidArgumentException(__('api.company_not_found'));
        }

        $expiresAt = trim((string) ($input['expires_at'] ?? ''));
        if ($expiresAt === '') {
            throw new InvalidArgumentException('expires_at is required');
        }

        $operatorUserId = isset($input['operator_user_id']) ? (int) $input['operator_user_id'] : null;
        if ($operatorUserId !== null && $operatorUserId <= 0) {
            $operatorUserId = null;
        }
        $operatorName = isset($input['operator_name']) ? trim((string) $input['operator_name']) : null;
        if ($operatorName === '') {
            $operatorName = null;
        }

        $remarkParts = [];
        $adjustReason = isset($input['adjust_reason']) ? trim((string) $input['adjust_reason']) : '';
        if ($adjustReason !== '') {
            $remarkParts[] = $adjustReason;
        }
        $remark = isset($input['remark']) ? trim((string) $input['remark']) : '';
        if ($remark !== '') {
            $remarkParts[] = $remark;
        }
        $mergedRemark = $remarkParts !== [] ? implode('：', $remarkParts) : null;

        $graceEndsAt = isset($input['grace_ends_at']) && $input['grace_ends_at'] !== null && $input['grace_ends_at'] !== ''
            ? $input['grace_ends_at']
            : null;

        try {
            $row = $this->subscriptions->extendPeriod(
                $companyId,
                $expiresAt,
                $graceEndsAt,
                $operatorUserId,
                $mergedRemark,
                $operatorName
            );
        } catch (InvalidArgumentException $e) {
            throw $e;
        }

        return [
            'company_id' => $companyId,
            'subscription' => $this->serializeSubscription($row),
        ];
    }

    /**
     * Paginated subscription change logs for a company (newest first).
     *
     * @param  array{action?: string|null, page?: int, limit?: int}  $filters
     * @return array{items: list<array<string, mixed>>, page: int, limit: int, total: int}
     */
    public function changeLogs(int $companyId, array $filters): array
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException(__('api.missing_company_id'));
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 20)));
        $action = isset($filters['action']) ? trim((string) $filters['action']) : '';

        $query = CompanySubscriptionChangeLog::query()->where('company_id', $companyId);
        if ($action !== '') {
            $query->where('action', $action);
        }

        /** @var LengthAwarePaginator<int, CompanySubscriptionChangeLog> $paginator */
        $paginator = $query->orderByDesc('id')->paginate($limit, ['*'], 'page', $page);

        $items = [];
        foreach ($paginator->items() as $row) {
            $items[] = $this->serializeChangeLog($row);
        }

        return [
            'items' => $items,
            'page' => $paginator->currentPage(),
            'limit' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * 企业账号列表（只读）。
     *
     * @return array{
     *     company_id: int,
     *     company_name: string,
     *     summary: array{total: int, super_admin_count: int, admin_count: int, employee_count: int},
     *     items: list<array<string, mixed>>
     * }
     */
    public function listAccounts(int $companyId): array
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException(__('api.missing_company_id'));
        }

        $platformId = PlatformCompany::configuredId();
        if ($platformId > 0 && $companyId === $platformId) {
            throw new InvalidArgumentException(__('api.company_not_found'));
        }

        $company = $this->companies->getById($companyId);
        if ($company === null) {
            throw new InvalidArgumentException(__('api.company_not_found'));
        }

        $payload = $this->orgSummaries->listAccounts($company);

        return [
            'company_id' => $companyId,
            'company_name' => (string) ($company->name ?? ''),
            'summary' => $payload['summary'],
            'items' => $payload['items'],
        ];
    }

    /**
     * 企业信息（认证资料 + 申请历史，只读）。
     *
     * @return array<string, mixed>
     */
    public function companyInfo(int $companyId): array
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException(__('api.missing_company_id'));
        }

        $platformId = PlatformCompany::configuredId();
        if ($platformId > 0 && $companyId === $platformId) {
            throw new InvalidArgumentException(__('api.company_not_found'));
        }

        $company = $this->companies->getById($companyId);
        if ($company === null) {
            throw new InvalidArgumentException(__('api.company_not_found'));
        }

        try {
            $me = $this->companyCert->getMe($companyId);
            $history = $this->companyCert->listMyApplications($companyId);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        return [
            'company_id' => (int) ($me['company_id'] ?? $companyId),
            'company_name' => (string) ($me['company_name'] ?? $company->name ?? ''),
            'certification_status' => (string) ($me['certification_status'] ?? '未认证'),
            'profile' => $me['profile'] ?? null,
            'history' => $history['items'] ?? [],
            'history_total' => (int) ($history['total'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeChangeLog(CompanySubscriptionChangeLog $row): array
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($row->payload_json) ? $row->payload_json : [];

        $fromPlanName = isset($payload['from_plan_name']) ? trim((string) $payload['from_plan_name']) : '';
        $toPlanName = isset($payload['to_plan_name']) ? trim((string) $payload['to_plan_name']) : '';
        $operatorName = isset($payload['operator_name']) ? trim((string) $payload['operator_name']) : '';

        $fromStatusLabel = isset($payload['from_status_label']) ? trim((string) $payload['from_status_label']) : '';
        $toStatusLabel = isset($payload['to_status_label']) ? trim((string) $payload['to_status_label']) : '';
        // Old rows without snapshot: still return Chinese labels from status codes.
        if ($fromStatusLabel === '') {
            $fromStatusLabel = (string) (CompanySubscriptionChangeLog::statusLabel($row->from_status) ?? '');
        }
        if ($toStatusLabel === '') {
            $toStatusLabel = (string) (CompanySubscriptionChangeLog::statusLabel($row->to_status) ?? '');
        }

        return [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'subscription_id' => $row->subscription_id !== null ? (int) $row->subscription_id : null,
            'action' => (string) $row->action,
            'from_plan_id' => $row->from_plan_id !== null ? (int) $row->from_plan_id : null,
            'to_plan_id' => $row->to_plan_id !== null ? (int) $row->to_plan_id : null,
            'from_plan_name' => $fromPlanName !== '' ? $fromPlanName : null,
            'to_plan_name' => $toPlanName !== '' ? $toPlanName : null,
            'from_expires_at' => optional($row->from_expires_at)->toIso8601String(),
            'to_expires_at' => optional($row->to_expires_at)->toIso8601String(),
            'from_status' => $row->from_status,
            'to_status' => $row->to_status,
            'from_status_label' => $fromStatusLabel !== '' ? $fromStatusLabel : null,
            'to_status_label' => $toStatusLabel !== '' ? $toStatusLabel : null,
            'operator_user_id' => $row->operator_user_id !== null ? (int) $row->operator_user_id : null,
            'operator_name' => $operatorName !== '' ? $operatorName : null,
            'remark' => $row->remark,
            'payload_json' => $payload !== [] ? $payload : null,
            'created_at' => optional($row->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSubscription(CompanySubscription $row): array
    {
        return [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'plan_id' => (int) $row->plan_id,
            'plan_code' => $row->plan_code,
            'plan_name' => $row->plan_name,
            'is_current' => (int) $row->is_current,
            'status' => (string) $row->status,
            'source' => (string) $row->source,
            'started_at' => optional($row->started_at)->toIso8601String(),
            'expires_at' => optional($row->expires_at)->toIso8601String(),
            'grace_ends_at' => optional($row->grace_ends_at)->toIso8601String(),
            'default_days_snapshot' => (int) $row->default_days_snapshot,
            'grace_days_snapshot' => (int) $row->grace_days_snapshot,
            'charge_mode_snapshot' => $row->charge_mode_snapshot,
            'operator_user_id' => $row->operator_user_id !== null ? (int) $row->operator_user_id : null,
            'remark' => $row->remark,
        ];
    }

    private function baseCompanyQuery(): Builder
    {
        $query = Company::query();
        $platformId = PlatformCompany::configuredId();
        if ($platformId > 0) {
            $query->where('id', '!=', $platformId);
        }

        return $query;
    }

    /**
     * Count current subscriptions by effective lifecycle (date-based), not raw status alone.
     * Frozen stays explicit; other is_current rows use expires_at / grace_ends_at.
     *
     * @return array{active: int, grace: int, expired: int, frozen: int, other: int}
     */
    private function subscriptionStatusCounts(int $platformId): array
    {
        $latestIds = DB::table('company_subscriptions')
            ->selectRaw('MAX(id)')
            ->where('is_current', 1)
            ->where('company_id', '>', 0)
            ->when($platformId > 0, function ($query) use ($platformId) {
                $query->where('company_id', '!=', $platformId);
            })
            ->groupBy('company_id');

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $frozen = CompanySubscription::STATUS_FROZEN;
        $cancelled = CompanySubscription::STATUS_CANCELLED;
        $superseded = CompanySubscription::STATUS_SUPERSEDED;

        $row = DB::table('company_subscriptions')
            ->whereIn('id', $latestIds)
            ->selectRaw(
                'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as frozen,
                SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as other,
                SUM(CASE WHEN status NOT IN (?, ?, ?) AND (expires_at IS NULL OR expires_at > ?) THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status NOT IN (?, ?, ?) AND expires_at IS NOT NULL AND expires_at <= ? AND COALESCE(grace_ends_at, expires_at) >= ? THEN 1 ELSE 0 END) as grace,
                SUM(CASE WHEN status NOT IN (?, ?, ?) AND expires_at IS NOT NULL AND COALESCE(grace_ends_at, expires_at) < ? THEN 1 ELSE 0 END) as expired',
                [
                    $frozen,
                    $cancelled,
                    $superseded,
                    $frozen,
                    $cancelled,
                    $superseded,
                    $now,
                    $frozen,
                    $cancelled,
                    $superseded,
                    $now,
                    $now,
                    $frozen,
                    $cancelled,
                    $superseded,
                    $now,
                ]
            )
            ->first();

        return [
            'active' => (int) ($row->active ?? 0),
            'grace' => (int) ($row->grace ?? 0),
            'expired' => (int) ($row->expired ?? 0),
            'frozen' => (int) ($row->frozen ?? 0),
            'other' => (int) ($row->other ?? 0),
        ];
    }

    private function assertPlanCertificationScope(int $companyId, mixed $scope): void
    {
        $statuses = $this->resolveCertStatuses([$companyId]);
        $status = $statuses[$companyId] ?? CompanyCertStatusResolver::CERT_UNCERTIFIED;
        $message = PlanCertificationScope::rejectionMessage(
            is_string($scope) ? $scope : null,
            $status,
        );
        if ($message !== null) {
            throw new InvalidArgumentException($message);
        }
    }

    /**
     * @param  list<int>  $companyIds
     * @return array<int, string>
     */
    private function resolveCertStatuses(array $companyIds): array
    {
        if ($companyIds === []) {
            return [];
        }

        $profiles = CompanyCertProfile::query()
            ->whereIn('company_id', $companyIds)
            ->get()
            ->keyBy(static fn (CompanyCertProfile $p) => (int) $p->company_id);

        $latestApps = CompanyCertApplication::query()
            ->whereIn('company_id', $companyIds)
            ->orderByDesc('id')
            ->get()
            ->unique('company_id')
            ->keyBy(static fn (CompanyCertApplication $a) => (int) $a->company_id);

        $out = [];
        foreach ($companyIds as $companyId) {
            /** @var CompanyCertProfile|null $profile */
            $profile = $profiles->get($companyId);
            /** @var CompanyCertApplication|null $app */
            $app = $latestApps->get($companyId);
            $out[$companyId] = $this->certStatus->resolve($profile, $app);
        }

        return $out;
    }

    /**
     * @param  array{super_admin_name: string|null, admin_count: int, employee_count: int}  $orgSummary
     * @param  array{customer_portrait: string|null, followers: list<array{id: string, name: string}>}  $followUp
     * @return array<string, mixed>
     */
    private function toListItem(
        Company $company,
        ?CompanySubscription $sub,
        string $certificationStatus,
        array $orgSummary,
        ?CompanyContract $contract = null,
        array $followUp = ['customer_portrait' => null, 'followers' => []]
    ): array {
        $now = Carbon::now();
        $expiresAt = $sub?->expires_at;
        $remainingDays = null;
        if ($expiresAt !== null) {
            $remainingDays = (int) $now->copy()->startOfDay()->diffInDays($expiresAt->copy()->startOfDay(), false);
        }

        return [
            'company_id' => (int) $company->id,
            'company_name' => (string) $company->name,
            'company_code' => (string) $company->code,
            'contact' => $company->contact,
            'account_status' => (string) ($company->status ?? 'active'),
            'status' => (string) ($company->status ?? 'active'),
            'certification_status' => $certificationStatus,
            'plan_id' => $sub !== null ? (int) $sub->plan_id : ($company->plan_id !== null ? (int) $company->plan_id : null),
            'plan_code' => $sub?->plan_code,
            'plan_name' => $sub?->plan_name,
            'charge_mode' => $sub?->charge_mode_snapshot,
            'subscription_status' => $sub !== null
                ? CompanySubscription::deriveLifecycleStatus(
                    $sub->expires_at,
                    $sub->grace_ends_at,
                    $sub->status
                )
                : null,
            'subscription_source' => $sub?->source,
            'started_at' => optional($sub?->started_at)->toIso8601String(),
            'expires_at' => optional($expiresAt)->toIso8601String(),
            'grace_ends_at' => optional($sub?->grace_ends_at)->toIso8601String(),
            'remaining_days' => $remainingDays,
            'super_admin_name' => $orgSummary['super_admin_name'],
            'admin_count' => (int) $orgSummary['admin_count'],
            'employee_count' => (int) $orgSummary['employee_count'],
            'contract_status' => $contract !== null ? (string) $contract->status : null,
            'payment_status' => $contract !== null ? (string) $contract->payment_status : null,
            'customer_portrait' => $followUp['customer_portrait'] ?? null,
            'followers' => array_values($followUp['followers'] ?? []),
            'has_special_privilege' => false,
        ];
    }
}
