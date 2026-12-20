<?php

namespace App\Domain\Companies;

use App\Domain\Org\UsersServiceClient;
use App\Models\Company;
use App\Models\CompanyStatusLog;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class CompanyStatusService
{
    public function __construct(
        private readonly UsersServiceClient $usersService,
    ) {}

    /**
     * @param  array{reason_type?: string, reason?: string, operator_id?: int, operator_name?: string, notify_admin?: bool}  $params
     * @return array<string, mixed>
     */
    public function suspend(int $companyId, array $params): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw new InvalidArgumentException("\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}");
        }

        if ($company->status === Company::STATUS_SUSPENDED) {
            throw new InvalidArgumentException("\u{8be5}\u{4f01}\u{4e1a}\u{5df2}\u{5904}\u{4e8e}\u{5173}\u{505c}\u{72b6}\u{6001}");
        }

        $fromStatus = $company->status ?? Company::STATUS_ACTIVE;
        $reason = trim((string) ($params['reason'] ?? ''));
        $reasonType = trim((string) ($params['reason_type'] ?? 'other'));
        $now = Carbon::now();

        $company->forceFill([
            'status' => Company::STATUS_SUSPENDED,
            'suspended_at' => $now,
            'suspended_reason' => $reason !== '' ? mb_substr($reason, 0, 500) : null,
        ])->save();

        CompanyStatusLog::query()->create([
            'company_id' => $companyId,
            'from_status' => $fromStatus,
            'to_status' => Company::STATUS_SUSPENDED,
            'reason_type' => in_array($reasonType, ['violation', 'overdue', 'other'], true) ? $reasonType : 'other',
            'reason' => $reason !== '' ? mb_substr($reason, 0, 500) : null,
            'operator_id' => $params['operator_id'] ?? null,
            'operator_name' => isset($params['operator_name']) ? mb_substr((string) $params['operator_name'], 0, 64) : null,
        ]);

        $loggedOut = $this->forceLogoutCompany($companyId);

        return [
            'company_id' => $companyId,
            'status' => Company::STATUS_SUSPENDED,
            'suspended_at' => $now->toIso8601String(),
            'logged_out_count' => $loggedOut,
            'message' => "\u{4f01}\u{4e1a}\u{5df2}\u{5173}\u{505c}\u{ff0c}\u{5df2}\u{5f3a}\u{5236}\u{4e0b}\u{7ebf} {$loggedOut} \u{4e2a}\u{5728}\u{7ebf}\u{7528}\u{6237}",
        ];
    }

    /**
     * @param  array{reason?: string, operator_id?: int, operator_name?: string}  $params
     * @return array<string, mixed>
     */
    public function restore(int $companyId, array $params): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw new InvalidArgumentException("\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}");
        }

        $fromStatus = $company->status ?? Company::STATUS_ACTIVE;
        if (! in_array($fromStatus, [Company::STATUS_SUSPENDED, Company::STATUS_CANCELLED], true)) {
            throw new InvalidArgumentException("\u{8be5}\u{4f01}\u{4e1a}\u{5f53}\u{524d}\u{72b6}\u{6001}\u{65e0}\u{6cd5}\u{6062}\u{590d}");
        }

        $reason = trim((string) ($params['reason'] ?? ''));

        $company->forceFill([
            'status' => Company::STATUS_ACTIVE,
            'suspended_at' => null,
            'suspended_reason' => null,
            'cancelled_at' => null,
        ])->save();

        CompanyStatusLog::query()->create([
            'company_id' => $companyId,
            'from_status' => $fromStatus,
            'to_status' => Company::STATUS_ACTIVE,
            'reason_type' => null,
            'reason' => $reason !== '' ? mb_substr($reason, 0, 500) : null,
            'operator_id' => $params['operator_id'] ?? null,
            'operator_name' => isset($params['operator_name']) ? mb_substr((string) $params['operator_name'], 0, 64) : null,
        ]);

        return [
            'company_id' => $companyId,
            'status' => Company::STATUS_ACTIVE,
            'message' => "\u{4f01}\u{4e1a}\u{5df2}\u{6062}\u{590d}\u{6b63}\u{5e38}",
        ];
    }

    /**
     * Keep the company row and memberships. Login rejects any non-active status.
     *
     * @param  array{reason?: string, operator_id?: int, operator_name?: string}  $params
     * @return array<string, mixed>
     */
    public function cancel(int $companyId, array $params = []): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw new InvalidArgumentException("\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}");
        }

        if ($company->status === Company::STATUS_CANCELLED) {
            throw new InvalidArgumentException("\u{8be5}\u{4f01}\u{4e1a}\u{5df2}\u{6ce8}\u{9500}");
        }

        $fromStatus = $company->status ?? Company::STATUS_ACTIVE;
        $reason = trim((string) ($params['reason'] ?? ''));
        $now = Carbon::now();

        $company->forceFill([
            'status' => Company::STATUS_CANCELLED,
            'cancelled_at' => $now,
        ])->save();

        CompanyStatusLog::query()->create([
            'company_id' => $companyId,
            'from_status' => $fromStatus,
            'to_status' => Company::STATUS_CANCELLED,
            'reason_type' => 'other',
            'reason' => $reason !== '' ? mb_substr($reason, 0, 500) : null,
            'operator_id' => $params['operator_id'] ?? null,
            'operator_name' => isset($params['operator_name']) ? mb_substr((string) $params['operator_name'], 0, 64) : null,
        ]);

        $loggedOut = $this->forceLogoutCompany($companyId);

        return [
            'company_id' => $companyId,
            'status' => Company::STATUS_CANCELLED,
            'cancelled_at' => $now->toIso8601String(),
            'logged_out_count' => $loggedOut,
            'message' => "\u{4f01}\u{4e1a}\u{5df2}\u{6ce8}\u{9500}\u{ff0c}\u{5df2}\u{5f3a}\u{5236}\u{4e0b}\u{7ebf} {$loggedOut} \u{4e2a}\u{5728}\u{7ebf}\u{7528}\u{6237}",
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>}
     */
    public function statusLogs(int $companyId): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw new InvalidArgumentException("\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}");
        }

        $logs = CompanyStatusLog::query()
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $items = [];
        foreach ($logs as $log) {
            $items[] = [
                'id' => (int) $log->id,
                'from_status' => (string) $log->from_status,
                'to_status' => (string) $log->to_status,
                'reason_type' => $log->reason_type,
                'reason' => $log->reason,
                'operator_id' => $log->operator_id,
                'operator_name' => $log->operator_name,
                'created_at' => optional($log->created_at)?->format('Y-m-d H:i:s'),
            ];
        }

        return ['items' => $items];
    }

    private function forceLogoutCompany(int $companyId): int
    {
        return $this->usersService->revokeCompanyTokens($companyId);
    }
}
