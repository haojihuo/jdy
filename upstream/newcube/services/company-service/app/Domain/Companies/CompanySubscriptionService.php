<?php

namespace App\Domain\Companies;

use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use App\Support\PlatformCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Enterprise plan subscription lifecycle (platform DB).
 *
 * Customer-manage tabs count is_current=1 rows by plan_id.
 * Plan catalog lives in rules-service; callers pass snapshot fields (no HTTP here).
 */
class CompanySubscriptionService
{
    /** Default trial plan id (newcube_rules.plans / TRIAL). */
    public const PLAN_TRIAL = 1;

    /** Free verified plan id (newcube_rules.plans / FREE-VERIFIED). */
    public const PLAN_FREE_VERIFIED = 2;

    public function getCurrent(int $companyId): ?CompanySubscription
    {
        /** @var CompanySubscription|null $row */
        $row = CompanySubscription::query()
            ->where('company_id', $companyId)
            ->where('is_current', 1)
            ->orderByDesc('id')
            ->first();

        return $row;
    }

    /**
     * Current subscription snapshot for the logged-in company (read-time lifecycle).
     *
     * @return array{
     *     company_id: int,
     *     plan_id: int|null,
     *     plan_code: string|null,
     *     plan_name: string|null,
     *     status: string|null,
     *     expires_at: string|null,
     *     grace_ends_at: string|null,
     *     remaining_days: int|null,
     *     readonly: bool,
     *     is_platform: bool
     * }
     */
    public function currentSnapshot(int $companyId): array
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException('company_id is required');
        }

        if (PlatformCompany::matches($companyId)) {
            return [
                'company_id' => $companyId,
                'plan_id' => null,
                'plan_code' => null,
                'plan_name' => null,
                'status' => CompanySubscription::STATUS_ACTIVE,
                'expires_at' => null,
                'grace_ends_at' => null,
                'remaining_days' => null,
                'readonly' => false,
                'is_platform' => true,
            ];
        }

        $sub = $this->getCurrent($companyId);
        if ($sub === null) {
            // Legacy / missing row: fail-open (do not lock the tenant).
            return [
                'company_id' => $companyId,
                'plan_id' => null,
                'plan_code' => null,
                'plan_name' => null,
                'status' => null,
                'expires_at' => null,
                'grace_ends_at' => null,
                'remaining_days' => null,
                'readonly' => false,
                'is_platform' => false,
            ];
        }

        $status = CompanySubscription::deriveLifecycleStatus(
            $sub->expires_at,
            $sub->grace_ends_at,
            (string) $sub->status
        );

        $remainingDays = null;
        if ($sub->expires_at !== null) {
            $remainingDays = (int) Carbon::now()->copy()->startOfDay()
                ->diffInDays($sub->expires_at->copy()->startOfDay(), false);
        }

        return [
            'company_id' => $companyId,
            'plan_id' => (int) $sub->plan_id,
            'plan_code' => $sub->plan_code,
            'plan_name' => $sub->plan_name,
            'status' => $status,
            'expires_at' => optional($sub->expires_at)->toIso8601String(),
            'grace_ends_at' => optional($sub->grace_ends_at)->toIso8601String(),
            'remaining_days' => $remainingDays,
            'readonly' => in_array($status, [
                CompanySubscription::STATUS_EXPIRED,
                CompanySubscription::STATUS_FROZEN,
            ], true),
            'is_platform' => false,
        ];
    }

    /**
     * Count companies whose current subscription uses the given plan.
     */
    public function countCompaniesForPlan(int $planId): int
    {
        if ($planId <= 0) {
            return 0;
        }

        return (int) CompanySubscription::query()
            ->where('plan_id', $planId)
            ->where('is_current', 1)
            ->distinct()
            ->count('company_id');
    }

    /**
     * @return array<int, int> plan_id => company count
     */
    public function countCompaniesGroupedByPlan(): array
    {
        $rows = CompanySubscription::query()
            ->selectRaw('plan_id, COUNT(DISTINCT company_id) as cnt')
            ->where('is_current', 1)
            ->groupBy('plan_id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->plan_id] = (int) $row->cnt;
        }

        return $out;
    }

    /**
     * Register default trial subscription. Skips platform company. Idempotent if current exists.
     *
     * @param  array{
     *     plan_id?: int,
     *     plan_code?: string|null,
     *     plan_name?: string|null,
     *     default_days?: int,
     *     grace_days?: int,
     *     charge_mode?: string|null
     * }  $planSnapshot
     */
    public function assignDefaultTrial(
        int $companyId,
        ?int $operatorUserId = null,
        array $planSnapshot = []
    ): ?CompanySubscription {
        if (PlatformCompany::matches($companyId)) {
            return null;
        }

        $existing = $this->getCurrent($companyId);
        if ($existing !== null) {
            return $existing;
        }

        $snapshot = $this->normalizeSnapshot(array_merge([
            'plan_id' => self::PLAN_TRIAL,
            'plan_code' => 'TRIAL',
            'plan_name' => 'Trial',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
        ], $planSnapshot));

        return $this->assign(
            $companyId,
            $snapshot,
            CompanySubscription::SOURCE_REGISTER_DEFAULT,
            $operatorUserId,
            null
        );
    }

    /**
     * First-cert upgrade: trial -> free verified. No-op when not on trial (protects custom plans).
     *
     * @param  array{
     *     plan_id?: int,
     *     plan_code?: string|null,
     *     plan_name?: string|null,
     *     default_days?: int,
     *     grace_days?: int,
     *     charge_mode?: string|null
     * }  $planSnapshot
     */
    public function promoteAfterFirstCert(
        int $companyId,
        ?int $operatorUserId = null,
        array $planSnapshot = []
    ): ?CompanySubscription {
        if (PlatformCompany::matches($companyId)) {
            return null;
        }

        $current = $this->getCurrent($companyId);
        if ($current !== null && (int) $current->plan_id !== self::PLAN_TRIAL) {
            return $current;
        }

        $snapshot = $this->normalizeSnapshot(array_merge([
            'plan_id' => self::PLAN_FREE_VERIFIED,
            'plan_code' => 'FREE-VERIFIED',
            'plan_name' => 'Free Verified',
            'default_days' => 30,
            'grace_days' => 7,
            'charge_mode' => 'free',
        ], $planSnapshot));

        if ($current === null) {
            return $this->assign(
                $companyId,
                $snapshot,
                CompanySubscription::SOURCE_CERT_UPGRADE,
                $operatorUserId,
                null
            );
        }

        return $this->changePlan(
            $companyId,
            $snapshot,
            CompanySubscription::SOURCE_CERT_UPGRADE,
            $operatorUserId,
            null
        );
    }

    /**
     * Backfill current subscription from legacy companies.plan_id.
     * Idempotent: returns existing current row when already present.
     * Skips platform companies (returns null).
     *
     * @param  array{
     *     plan_code?: string|null,
     *     plan_name?: string|null,
     *     default_days?: int,
     *     grace_days?: int,
     *     charge_mode?: string|null,
     *     started_at?: Carbon|string|null
     * }  $planSnapshot
     */
    public function migrateFromLegacyPlan(
        int $companyId,
        int $planId,
        array $planSnapshot = [],
        ?string $remark = null
    ): ?CompanySubscription {
        if (PlatformCompany::matches($companyId)) {
            return null;
        }

        $existing = $this->getCurrent($companyId);
        if ($existing !== null) {
            return $existing;
        }

        if ($planId <= 0) {
            throw new InvalidArgumentException('plan_id is required');
        }

        $defaults = $this->legacyDefaultsForPlan($planId);
        $snapshot = $this->normalizeSnapshot(array_merge($defaults, $planSnapshot, [
            'plan_id' => $planId,
        ]));

        return DB::transaction(function () use ($companyId, $snapshot, $remark) {
            $row = $this->createCurrentRow(
                $companyId,
                $snapshot,
                CompanySubscription::SOURCE_SYSTEM_MIGRATE,
                null,
                $remark
            );

            $this->writeLog([
                'company_id' => $companyId,
                'subscription_id' => (int) $row->id,
                'action' => CompanySubscriptionChangeLog::ACTION_MIGRATE,
                'from_plan_id' => null,
                'to_plan_id' => (int) $row->plan_id,
                'from_plan_name' => null,
                'to_plan_name' => $row->plan_name,
                'from_expires_at' => null,
                'to_expires_at' => $row->expires_at,
                'from_status' => null,
                'to_status' => (string) $row->status,
                'operator_user_id' => null,
                'operator_name' => null,
                'remark' => $remark ?? 'backfill from companies.plan_id',
            ]);

            return $row->refresh();
        });
    }

    /**
     * @return array{
     *     plan_id: int,
     *     plan_code: string,
     *     plan_name: string,
     *     default_days: int,
     *     grace_days: int,
     *     charge_mode: string
     * }
     */
    private function legacyDefaultsForPlan(int $planId): array
    {
        if ($planId === self::PLAN_TRIAL) {
            return [
                'plan_id' => self::PLAN_TRIAL,
                'plan_code' => 'TRIAL',
                'plan_name' => 'Trial',
                'default_days' => 15,
                'grace_days' => 3,
                'charge_mode' => 'free',
            ];
        }

        if ($planId === self::PLAN_FREE_VERIFIED) {
            return [
                'plan_id' => self::PLAN_FREE_VERIFIED,
                'plan_code' => 'FREE-VERIFIED',
                'plan_name' => 'Free Verified',
                'default_days' => 30,
                'grace_days' => 7,
                'charge_mode' => 'free',
            ];
        }

        return [
            'plan_id' => $planId,
            'plan_code' => 'PLAN-'.$planId,
            'plan_name' => 'Plan '.$planId,
            'default_days' => 0,
            'grace_days' => 0,
            'charge_mode' => 'free',
        ];
    }

    /**
     * Open a subscription as current (clears previous current rows).
     *
     * @param  array{
     *     plan_id: int,
     *     plan_code?: string|null,
     *     plan_name?: string|null,
     *     default_days?: int,
     *     grace_days?: int,
     *     charge_mode?: string|null,
     *     started_at?: Carbon|string|null,
     *     expires_at?: Carbon|string|null,
     *     grace_ends_at?: Carbon|string|null
     * }  $planSnapshot
     */
    public function assign(
        int $companyId,
        array $planSnapshot,
        string $source = CompanySubscription::SOURCE_MANUAL_ASSIGN,
        ?int $operatorUserId = null,
        ?string $remark = null,
        ?string $operatorName = null
    ): CompanySubscription {
        $this->assertCompanyId($companyId);
        $snapshot = $this->normalizeSnapshot($planSnapshot);

        return DB::transaction(function () use ($companyId, $snapshot, $source, $operatorUserId, $remark, $operatorName) {
            $previous = $this->getCurrent($companyId);
            $this->clearCurrent($companyId);

            $row = $this->createCurrentRow($companyId, $snapshot, $source, $operatorUserId, $remark);

            $this->writeLog([
                'company_id' => $companyId,
                'subscription_id' => (int) $row->id,
                'action' => CompanySubscriptionChangeLog::ACTION_ASSIGN,
                'from_plan_id' => $previous !== null ? (int) $previous->plan_id : null,
                'to_plan_id' => (int) $row->plan_id,
                'from_plan_name' => $previous?->plan_name,
                'to_plan_name' => $row->plan_name,
                'from_expires_at' => $previous?->expires_at,
                'to_expires_at' => $row->expires_at,
                'from_status' => $previous !== null ? (string) $previous->status : null,
                'to_status' => (string) $row->status,
                'operator_user_id' => $operatorUserId,
                'operator_name' => $operatorName,
                'remark' => $remark,
            ]);

            return $row->refresh();
        });
    }

    /**
     * Replace current subscription with another plan.
     *
     * @param  array{
     *     plan_id: int,
     *     plan_code?: string|null,
     *     plan_name?: string|null,
     *     default_days?: int,
     *     grace_days?: int,
     *     charge_mode?: string|null,
     *     started_at?: Carbon|string|null,
     *     expires_at?: Carbon|string|null,
     *     grace_ends_at?: Carbon|string|null
     * }  $planSnapshot
     */
    public function changePlan(
        int $companyId,
        array $planSnapshot,
        string $source = CompanySubscription::SOURCE_MANUAL_CHANGE,
        ?int $operatorUserId = null,
        ?string $remark = null,
        ?string $operatorName = null
    ): CompanySubscription {
        $this->assertCompanyId($companyId);
        $snapshot = $this->normalizeSnapshot($planSnapshot);

        return DB::transaction(function () use ($companyId, $snapshot, $source, $operatorUserId, $remark, $operatorName) {
            $previous = $this->getCurrent($companyId);
            if ($previous === null) {
                return $this->assign($companyId, $snapshot, $source, $operatorUserId, $remark, $operatorName);
            }

            $fromPlanId = (int) $previous->plan_id;
            $fromPlanName = $previous->plan_name;
            $fromExpires = $previous->expires_at;
            $fromStatus = (string) $previous->status;

            $previous->is_current = 0;
            $previous->status = CompanySubscription::STATUS_SUPERSEDED;
            $previous->operator_user_id = $operatorUserId;
            $previous->save();

            $row = $this->createCurrentRow($companyId, $snapshot, $source, $operatorUserId, $remark);

            $this->writeLog([
                'company_id' => $companyId,
                'subscription_id' => (int) $row->id,
                'action' => CompanySubscriptionChangeLog::ACTION_CHANGE,
                'from_plan_id' => $fromPlanId,
                'to_plan_id' => (int) $row->plan_id,
                'from_plan_name' => $fromPlanName,
                'to_plan_name' => $row->plan_name,
                'from_expires_at' => $fromExpires,
                'to_expires_at' => $row->expires_at,
                'from_status' => $fromStatus,
                'to_status' => (string) $row->status,
                'operator_user_id' => $operatorUserId,
                'operator_name' => $operatorName,
                'remark' => $remark,
            ]);

            return $row->refresh();
        });
    }

    /**
     * Record customer-type / payment / remark updates without changing the current plan row.
     */
    public function recordMetaChange(
        int $companyId,
        ?int $operatorUserId = null,
        ?string $remark = null,
        ?string $operatorName = null
    ): CompanySubscription {
        $this->assertCompanyId($companyId);

        $current = $this->getCurrent($companyId);
        if ($current === null) {
            throw new InvalidArgumentException('no current subscription');
        }

        $remark = $remark !== null ? trim($remark) : null;
        if ($remark === null || $remark === '') {
            throw new InvalidArgumentException('remark is required');
        }

        $this->writeLog([
            'company_id' => $companyId,
            'subscription_id' => (int) $current->id,
            'action' => CompanySubscriptionChangeLog::ACTION_CHANGE,
            'from_plan_id' => (int) $current->plan_id,
            'to_plan_id' => (int) $current->plan_id,
            'from_plan_name' => $current->plan_name,
            'to_plan_name' => $current->plan_name,
            'from_expires_at' => $current->expires_at,
            'to_expires_at' => $current->expires_at,
            'from_status' => (string) $current->status,
            'to_status' => (string) $current->status,
            'operator_user_id' => $operatorUserId,
            'operator_name' => $operatorName,
            'remark' => $remark,
        ]);

        return $current;
    }

    /**
     * Update current subscription period only.
     */
    public function extendPeriod(
        int $companyId,
        Carbon|string $expiresAt,
        Carbon|string|null $graceEndsAt = null,
        ?int $operatorUserId = null,
        ?string $remark = null,
        ?string $operatorName = null
    ): CompanySubscription {
        $this->assertCompanyId($companyId);

        return DB::transaction(function () use ($companyId, $expiresAt, $graceEndsAt, $operatorUserId, $remark, $operatorName) {
            $current = $this->getCurrent($companyId);
            if ($current === null) {
                throw new InvalidArgumentException('no current subscription');
            }

            $newExpires = Carbon::parse($expiresAt);
            $oldExpires = $current->expires_at;
            $action = ($oldExpires === null || $newExpires->gt($oldExpires))
                ? CompanySubscriptionChangeLog::ACTION_EXTEND
                : CompanySubscriptionChangeLog::ACTION_SHORTEN;

            $fromExpires = $current->expires_at;
            $fromStatus = (string) $current->status;

            $current->expires_at = $newExpires;
            if ($graceEndsAt !== null) {
                $current->grace_ends_at = Carbon::parse($graceEndsAt);
            } elseif ((int) $current->grace_days_snapshot > 0) {
                $current->grace_ends_at = $newExpires->copy()->addDays((int) $current->grace_days_snapshot);
            } else {
                $current->grace_ends_at = $newExpires;
            }
            $current->operator_user_id = $operatorUserId;
            // Sync status with dates (and keep frozen). Previously only revived expired→active.
            if ($current->status !== CompanySubscription::STATUS_FROZEN) {
                $current->status = CompanySubscription::deriveLifecycleStatus(
                    $current->expires_at,
                    $current->grace_ends_at,
                    (string) $current->status
                );
            }
            $current->save();

            $this->writeLog([
                'company_id' => $companyId,
                'subscription_id' => (int) $current->id,
                'action' => $action,
                'from_plan_id' => (int) $current->plan_id,
                'to_plan_id' => (int) $current->plan_id,
                'from_plan_name' => $current->plan_name,
                'to_plan_name' => $current->plan_name,
                'from_expires_at' => $fromExpires,
                'to_expires_at' => $current->expires_at,
                'from_status' => $fromStatus,
                'to_status' => (string) $current->status,
                'operator_user_id' => $operatorUserId,
                'operator_name' => $operatorName,
                'remark' => $remark,
            ]);

            return $current->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $planSnapshot
     * @return array{
     *     plan_id: int,
     *     plan_code: string|null,
     *     plan_name: string|null,
     *     default_days: int,
     *     grace_days: int,
     *     charge_mode: string|null,
     *     started_at: Carbon,
     *     expires_at: Carbon|null,
     *     grace_ends_at: Carbon|null
     * }
     */
    private function normalizeSnapshot(array $planSnapshot): array
    {
        $planId = (int) ($planSnapshot['plan_id'] ?? 0);
        if ($planId <= 0) {
            throw new InvalidArgumentException('plan_id is required');
        }

        $defaultDays = max(0, (int) ($planSnapshot['default_days'] ?? 0));
        $graceDays = max(0, (int) ($planSnapshot['grace_days'] ?? 0));

        $startedAt = isset($planSnapshot['started_at']) && $planSnapshot['started_at'] !== null
            ? Carbon::parse($planSnapshot['started_at'])
            : Carbon::now();

        if (array_key_exists('expires_at', $planSnapshot) && $planSnapshot['expires_at'] !== null) {
            $expiresAt = Carbon::parse($planSnapshot['expires_at']);
        } elseif ($defaultDays > 0) {
            $expiresAt = $startedAt->copy()->addDays($defaultDays);
        } else {
            $expiresAt = null;
        }

        if (array_key_exists('grace_ends_at', $planSnapshot) && $planSnapshot['grace_ends_at'] !== null) {
            $graceEndsAt = Carbon::parse($planSnapshot['grace_ends_at']);
        } elseif ($expiresAt !== null) {
            $graceEndsAt = $graceDays > 0
                ? $expiresAt->copy()->addDays($graceDays)
                : $expiresAt->copy();
        } else {
            $graceEndsAt = null;
        }

        return [
            'plan_id' => $planId,
            'plan_code' => isset($planSnapshot['plan_code']) ? (string) $planSnapshot['plan_code'] : null,
            'plan_name' => isset($planSnapshot['plan_name']) ? (string) $planSnapshot['plan_name'] : null,
            'default_days' => $defaultDays,
            'grace_days' => $graceDays,
            'charge_mode' => isset($planSnapshot['charge_mode']) ? (string) $planSnapshot['charge_mode'] : null,
            'started_at' => $startedAt,
            'expires_at' => $expiresAt,
            'grace_ends_at' => $graceEndsAt,
        ];
    }

    /**
     * @param  array{
     *     plan_id: int,
     *     plan_code: string|null,
     *     plan_name: string|null,
     *     default_days: int,
     *     grace_days: int,
     *     charge_mode: string|null,
     *     started_at: Carbon,
     *     expires_at: Carbon|null,
     *     grace_ends_at: Carbon|null
     * }  $snapshot
     */
    private function createCurrentRow(
        int $companyId,
        array $snapshot,
        string $source,
        ?int $operatorUserId,
        ?string $remark
    ): CompanySubscription {
        /** @var CompanySubscription $row */
        $row = CompanySubscription::query()->create([
            'company_id' => $companyId,
            'plan_id' => $snapshot['plan_id'],
            'plan_code' => $snapshot['plan_code'],
            'plan_name' => $snapshot['plan_name'],
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => $source,
            'started_at' => $snapshot['started_at'],
            'expires_at' => $snapshot['expires_at'],
            'grace_ends_at' => $snapshot['grace_ends_at'],
            'default_days_snapshot' => $snapshot['default_days'],
            'grace_days_snapshot' => $snapshot['grace_days'],
            'charge_mode_snapshot' => $snapshot['charge_mode'],
            'operator_user_id' => $operatorUserId,
            'remark' => $remark,
        ]);

        return $row;
    }

    private function clearCurrent(int $companyId): void
    {
        CompanySubscription::query()
            ->where('company_id', $companyId)
            ->where('is_current', 1)
            ->update([
                'is_current' => 0,
                'status' => CompanySubscription::STATUS_SUPERSEDED,
            ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeLog(array $payload): void
    {
        /** @var array<string, mixed> $payloadJson */
        $payloadJson = [];
        if (isset($payload['payload_json']) && is_array($payload['payload_json'])) {
            $payloadJson = $payload['payload_json'];
        }

        $fromStatus = isset($payload['from_status']) && $payload['from_status'] !== null && $payload['from_status'] !== ''
            ? (string) $payload['from_status']
            : null;
        $toStatus = isset($payload['to_status']) && $payload['to_status'] !== null && $payload['to_status'] !== ''
            ? (string) $payload['to_status']
            : null;

        if (! array_key_exists('from_status_label', $payloadJson)) {
            $label = CompanySubscriptionChangeLog::statusLabel($fromStatus);
            if ($label !== null) {
                $payloadJson['from_status_label'] = $label;
            }
        }
        if (! array_key_exists('to_status_label', $payloadJson)) {
            $label = CompanySubscriptionChangeLog::statusLabel($toStatus);
            if ($label !== null) {
                $payloadJson['to_status_label'] = $label;
            }
        }

        foreach (['from_plan_name', 'to_plan_name', 'operator_name'] as $key) {
            if (! array_key_exists($key, $payloadJson) && array_key_exists($key, $payload)) {
                $value = $payload[$key];
                if (is_string($value)) {
                    $trimmed = trim($value);
                    if ($trimmed !== '') {
                        $payloadJson[$key] = $trimmed;
                    }
                }
            }
        }

        CompanySubscriptionChangeLog::query()->create([
            'company_id' => (int) $payload['company_id'],
            'subscription_id' => $payload['subscription_id'] ?? null,
            'action' => (string) $payload['action'],
            'from_plan_id' => $payload['from_plan_id'] ?? null,
            'to_plan_id' => $payload['to_plan_id'] ?? null,
            'from_expires_at' => $payload['from_expires_at'] ?? null,
            'to_expires_at' => $payload['to_expires_at'] ?? null,
            'from_status' => $payload['from_status'] ?? null,
            'to_status' => $payload['to_status'] ?? null,
            'operator_user_id' => $payload['operator_user_id'] ?? null,
            'remark' => $payload['remark'] ?? null,
            'payload_json' => $payloadJson !== [] ? $payloadJson : null,
            'created_at' => Carbon::now(),
        ]);
    }

    private function assertCompanyId(int $companyId): void
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException('company_id is required');
        }
    }
}
