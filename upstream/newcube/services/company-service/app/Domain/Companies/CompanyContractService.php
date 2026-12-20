<?php

namespace App\Domain\Companies;

use App\Models\Company;
use App\Models\CompanyContract;
use App\Models\CompanySubscription;
use App\Support\PlatformCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Platform company contracts (CRUD + list + summary).
 */
class CompanyContractService
{
    /**
     * @param  array{
     *     keyword?: string|null,
     *     status?: string|null,
     *     payment_status?: string|null,
     *     company_id?: int|null,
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
    public function list(array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 20)));

        $query = $this->baseListQuery($filters);
        $total = (clone $query)->count();
        $rows = $query
            ->orderByDesc('id')
            ->forPage($page, $limit)
            ->get();

        $companyNames = $this->companyNameMap(
            $rows->pluck('company_id')->map(static fn ($id) => (int) $id)->all()
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->toArray($row, $companyNames[(int) $row->company_id] ?? null);
        }

        return [
            'items' => $items,
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ];
    }

    /**
     * @param  array{
     *     keyword?: string|null,
     *     status?: string|null,
     *     payment_status?: string|null,
     *     company_id?: int|null
     * }  $filters
     * @return array{
     *     records: int,
     *     active: int,
     *     total_amount: string,
     *     paid_amount: string
     * }
     */
    public function summary(array $filters = []): array
    {
        $query = $this->baseListQuery($filters);

        $records = (clone $query)->count();
        $active = (clone $query)->where('status', CompanyContract::STATUS_ACTIVE)->count();
        $totalAmount = (clone $query)->sum('contract_amount');
        $paidAmount = (clone $query)->sum('payment_amount');

        return [
            'records' => $records,
            'active' => $active,
            'total_amount' => $this->money((float) $totalAmount),
            'paid_amount' => $this->money((float) $paidAmount),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(int $id): array
    {
        $row = CompanyContract::query()->whereKey($id)->first();
        if ($row === null) {
            throw new InvalidArgumentException('contract not found');
        }

        $names = $this->companyNameMap([(int) $row->company_id]);

        return $this->toArray($row, $names[(int) $row->company_id] ?? null);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function create(int $companyId, array $payload): array
    {
        $this->assertCompanyExists($companyId);

        $attrs = $this->normalizeWritable($payload, true);
        $attrs['company_id'] = $companyId;
        if (! isset($attrs['contract_no']) || trim((string) $attrs['contract_no']) === '') {
            $signed = $attrs['signed_at'] ?? null;
            $attrs['contract_no'] = $this->allocateContractNo(
                $signed instanceof Carbon ? $signed : null
            );
        } else {
            $this->assertContractNoAvailable((string) $attrs['contract_no']);
        }

        if (! isset($attrs['source']) || $attrs['source'] === null || $attrs['source'] === '') {
            $attrs['source'] = CompanyContract::SOURCE_MANUAL;
        }

        // Manual create is limited to paid-plan companies; plan_change_auto is gated upstream.
        if (($attrs['source'] ?? '') === CompanyContract::SOURCE_MANUAL) {
            $this->assertPaidPlanCompany($companyId);
        }

        /** @var CompanyContract $row */
        $row = CompanyContract::query()->create($attrs);
        $names = $this->companyNameMap([$companyId]);

        return $this->toArray($row->fresh() ?? $row, $names[$companyId] ?? null);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function update(int $companyId, int $id, array $payload): array
    {
        $this->assertCompanyExists($companyId);

        /** @var CompanyContract|null $row */
        $row = CompanyContract::query()
            ->whereKey($id)
            ->where('company_id', $companyId)
            ->first();
        if ($row === null) {
            throw new InvalidArgumentException('contract not found');
        }

        $attrs = $this->normalizeWritable($payload, false);
        if (array_key_exists('contract_no', $attrs)) {
            $no = trim((string) ($attrs['contract_no'] ?? ''));
            if ($no === '') {
                unset($attrs['contract_no']);
            } elseif ($no !== (string) $row->contract_no) {
                $this->assertContractNoAvailable($no, $id);
                $attrs['contract_no'] = $no;
            } else {
                unset($attrs['contract_no']);
            }
        }

        if ($attrs !== []) {
            $row->fill($attrs);
            $row->save();
        }

        $names = $this->companyNameMap([$companyId]);

        return $this->toArray($row->fresh() ?? $row, $names[$companyId] ?? null);
    }

    public function delete(int $companyId, int $id): void
    {
        $this->assertCompanyExists($companyId);

        $deleted = CompanyContract::query()
            ->whereKey($id)
            ->where('company_id', $companyId)
            ->delete();

        if ($deleted < 1) {
            throw new InvalidArgumentException('contract not found');
        }
    }

    /**
     * Auto-create an active contract after switching to a paid plan.
     *
     * @param  array{
     *     plan_id?: int|null,
     *     plan_name?: string|null,
     *     started_at?: string|null,
     *     expires_at?: string|null,
     *     payment_status?: string|null,
     *     operator_user_id?: int|null,
     *     remark?: string|null
     * }  $input
     * @return array<string, mixed>
     */
    public function createFromPlanChange(int $companyId, array $input): array
    {
        $today = Carbon::now()->toDateString();
        $paymentStatus = isset($input['payment_status'])
            ? trim((string) $input['payment_status'])
            : CompanyContract::PAYMENT_UNPAID;
        if ($paymentStatus === '' || ! in_array($paymentStatus, CompanyContract::PAYMENT_STATUSES, true)) {
            $paymentStatus = CompanyContract::PAYMENT_UNPAID;
        }

        $payload = [
            'plan_id' => $input['plan_id'] ?? null,
            'plan_name' => $input['plan_name'] ?? null,
            'status' => CompanyContract::STATUS_ACTIVE,
            'payment_status' => $paymentStatus,
            'plan_changed_at' => $today,
            'started_at' => $input['started_at'] ?? $today,
            'expires_at' => $input['expires_at'] ?? null,
            'signed_at' => $today,
            'source' => CompanyContract::SOURCE_PLAN_CHANGE_AUTO,
            'operator_user_id' => $input['operator_user_id'] ?? null,
            'remark' => $input['remark'] ?? null,
        ];

        if ($paymentStatus === CompanyContract::PAYMENT_PAID) {
            $payload['payment_date'] = $today;
        }

        return $this->create($companyId, $payload);
    }

    /**
     * Latest active contract per company (highest id wins).
     *
     * @param  list<int>  $companyIds
     * @return array<int, CompanyContract>
     */
    public function latestActiveByCompanyIds(array $companyIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $companyIds),
            static fn (int $id) => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $rows = CompanyContract::query()
            ->whereIn('company_id', $ids)
            ->where('status', CompanyContract::STATUS_ACTIVE)
            ->orderByDesc('id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $companyId = (int) $row->company_id;
            if (! isset($out[$companyId])) {
                $out[$companyId] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  array{
     *     keyword?: string|null,
     *     status?: string|null,
     *     payment_status?: string|null,
     *     company_id?: int|null
     * }  $filters
     * @return Builder<CompanyContract>
     */
    private function baseListQuery(array $filters): Builder
    {
        $query = CompanyContract::query();

        $platformId = PlatformCompany::configuredId();
        if ($platformId > 0) {
            $query->where('company_id', '!=', $platformId);
        }

        $companyId = isset($filters['company_id']) ? (int) $filters['company_id'] : 0;
        if ($companyId > 0) {
            $query->where('company_id', $companyId);
        }

        $status = isset($filters['status']) ? trim((string) $filters['status']) : '';
        if ($status !== '') {
            if (! in_array($status, CompanyContract::STATUSES, true)) {
                throw new InvalidArgumentException('invalid status');
            }
            $query->where('status', $status);
        }

        $paymentStatus = isset($filters['payment_status'])
            ? trim((string) $filters['payment_status'])
            : '';
        if ($paymentStatus !== '') {
            if (! in_array($paymentStatus, CompanyContract::PAYMENT_STATUSES, true)) {
                throw new InvalidArgumentException('invalid payment_status');
            }
            $query->where('payment_status', $paymentStatus);
        }

        $keyword = isset($filters['keyword']) ? trim((string) $filters['keyword']) : '';
        if ($keyword !== '') {
            $like = '%'.$keyword.'%';
            $matchingCompanyIds = Company::query()
                ->where(static function (Builder $q) use ($like): void {
                    $q->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like);
                })
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();

            $query->where(static function (Builder $q) use ($like, $matchingCompanyIds): void {
                $q->where('contract_no', 'like', $like)
                    ->orWhere('plan_name', 'like', $like);
                if ($matchingCompanyIds !== []) {
                    $q->orWhereIn('company_id', $matchingCompanyIds);
                }
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeWritable(array $payload, bool $isCreate): array
    {
        $out = [];

        if (array_key_exists('plan_id', $payload)) {
            $planId = $payload['plan_id'];
            $out['plan_id'] = $planId === null || $planId === '' ? null : (int) $planId;
        }

        if (array_key_exists('plan_name', $payload)) {
            $name = $payload['plan_name'];
            $out['plan_name'] = $name === null ? null : trim((string) $name);
        }

        if (array_key_exists('contract_no', $payload)) {
            $out['contract_no'] = $payload['contract_no'] === null
                ? null
                : trim((string) $payload['contract_no']);
        }

        if (array_key_exists('status', $payload) || $isCreate) {
            $status = isset($payload['status'])
                ? trim((string) $payload['status'])
                : CompanyContract::STATUS_DRAFT;
            if ($status === '') {
                $status = CompanyContract::STATUS_DRAFT;
            }
            if (! in_array($status, CompanyContract::STATUSES, true)) {
                throw new InvalidArgumentException('invalid status');
            }
            $out['status'] = $status;
        }

        if (array_key_exists('payment_status', $payload) || $isCreate) {
            $paymentStatus = isset($payload['payment_status'])
                ? trim((string) $payload['payment_status'])
                : CompanyContract::PAYMENT_UNPAID;
            if ($paymentStatus === '') {
                $paymentStatus = CompanyContract::PAYMENT_UNPAID;
            }
            if (! in_array($paymentStatus, CompanyContract::PAYMENT_STATUSES, true)) {
                throw new InvalidArgumentException('invalid payment_status');
            }
            $out['payment_status'] = $paymentStatus;
        }

        foreach (['contract_amount', 'payment_amount'] as $moneyKey) {
            if (! array_key_exists($moneyKey, $payload)) {
                continue;
            }
            $raw = $payload[$moneyKey];
            if ($raw === null || $raw === '') {
                $out[$moneyKey] = null;
            } else {
                $out[$moneyKey] = round((float) $raw, 2);
            }
        }

        foreach ([
            'plan_changed_at',
            'started_at',
            'expires_at',
            'signed_at',
            'planned_payment_at',
            'payment_date',
        ] as $dateKey) {
            if (! array_key_exists($dateKey, $payload)) {
                continue;
            }
            $out[$dateKey] = $this->parseDate($payload[$dateKey], $dateKey);
        }

        if (array_key_exists('payment_method', $payload)) {
            $method = $payload['payment_method'];
            $out['payment_method'] = $method === null ? null : trim((string) $method);
        }

        foreach (['contract_file_id', 'payment_voucher_file_id', 'operator_user_id'] as $idKey) {
            if (! array_key_exists($idKey, $payload)) {
                continue;
            }
            $raw = $payload[$idKey];
            $out[$idKey] = $raw === null || $raw === '' ? null : (int) $raw;
        }

        if (array_key_exists('source', $payload)) {
            $source = trim((string) ($payload['source'] ?? ''));
            if ($source === '') {
                $source = CompanyContract::SOURCE_MANUAL;
            }
            if (! in_array($source, CompanyContract::SOURCES, true)) {
                throw new InvalidArgumentException('invalid source');
            }
            $out['source'] = $source;
        }

        if (array_key_exists('remark', $payload)) {
            $remark = $payload['remark'];
            $out['remark'] = $remark === null ? null : trim((string) $remark);
        }

        return $out;
    }

    private function parseDate(mixed $value, string $field): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            throw new InvalidArgumentException("invalid {$field}");
        }
    }

    private function allocateContractNo(?Carbon $signedAt = null): string
    {
        $ym = ($signedAt ?? Carbon::now())->format('Ym');
        $prefix = 'HT-'.$ym.'-';

        $latest = CompanyContract::query()
            ->where('contract_no', 'like', $prefix.'%')
            ->orderByDesc('contract_no')
            ->value('contract_no');

        $seq = 1;
        if (is_string($latest) && preg_match('/^HT-\d{6}-(\d+)$/', $latest, $m) === 1) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('HT-%s-%04d', $ym, $seq);
    }

    private function assertContractNoAvailable(string $contractNo, ?int $exceptId = null): void
    {
        $query = CompanyContract::query()->where('contract_no', $contractNo);
        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }
        if ($query->exists()) {
            throw new InvalidArgumentException('contract_no already exists');
        }
    }

    private function assertCompanyExists(int $companyId): void
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException('company not found');
        }
        if (PlatformCompany::matches($companyId)) {
            throw new InvalidArgumentException('platform company cannot have customer contracts');
        }
        if (! Company::query()->whereKey($companyId)->exists()) {
            throw new InvalidArgumentException('company not found');
        }
    }

    private function assertPaidPlanCompany(int $companyId): void
    {
        $mode = CompanySubscription::query()
            ->where('company_id', $companyId)
            ->where('is_current', 1)
            ->value('charge_mode_snapshot');

        if ($mode !== 'paid') {
            throw new InvalidArgumentException('only paid plan companies can create contracts');
        }
    }

    /**
     * @param  list<int>  $companyIds
     * @return array<int, string>
     */
    private function companyNameMap(array $companyIds): array
    {
        $ids = array_values(array_unique(array_filter($companyIds, static fn (int $id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        /** @var array<int, string> $map */
        $map = [];
        $rows = Company::query()->whereIn('id', $ids)->get(['id', 'name']);
        foreach ($rows as $row) {
            $map[(int) $row->id] = (string) $row->name;
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(CompanyContract $row, ?string $companyName): array
    {
        return [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'company_name' => $companyName,
            'plan_id' => $row->plan_id !== null ? (int) $row->plan_id : null,
            'plan_name' => $row->plan_name,
            'contract_no' => (string) $row->contract_no,
            'status' => (string) $row->status,
            'payment_status' => (string) $row->payment_status,
            'contract_amount' => $row->contract_amount !== null
                ? $this->money((float) $row->contract_amount)
                : null,
            'payment_amount' => $row->payment_amount !== null
                ? $this->money((float) $row->payment_amount)
                : null,
            'plan_changed_at' => $this->formatDate($row->plan_changed_at),
            'started_at' => $this->formatDate($row->started_at),
            'expires_at' => $this->formatDate($row->expires_at),
            'signed_at' => $this->formatDate($row->signed_at),
            'planned_payment_at' => $this->formatDate($row->planned_payment_at),
            'payment_date' => $this->formatDate($row->payment_date),
            'payment_method' => $row->payment_method,
            'contract_file_id' => $row->contract_file_id !== null ? (int) $row->contract_file_id : null,
            'payment_voucher_file_id' => $row->payment_voucher_file_id !== null
                ? (int) $row->payment_voucher_file_id
                : null,
            'source' => (string) $row->source,
            'operator_user_id' => $row->operator_user_id !== null ? (int) $row->operator_user_id : null,
            'remark' => $row->remark,
            'created_at' => $this->formatDateTime($row->created_at),
            'updated_at' => $this->formatDateTime($row->updated_at),
        ];
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof Carbon) {
            return $value->format('Y-m-d');
        }

        try {
            return Carbon::parse((string) $value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof Carbon) {
            return $value->toIso8601String();
        }

        try {
            return Carbon::parse((string) $value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
