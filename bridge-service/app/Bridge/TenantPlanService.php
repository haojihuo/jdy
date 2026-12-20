<?php

namespace App\Bridge;

use App\Models\BridgeTenant;
use App\Models\BridgeTenantPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 契约 v1.2 §4.5 TENANT_PLAN：普惠智巡推来的租户套餐快照 → bridge_tenant_plan。
 *
 *  - 乱序保护：snapshotAt 比已应用的更早 → 丢弃（调用方返回 2xx）
 *  - 锁定：status ≠ ACTIVE 或 lowcodeEnabled = false → locked（只读、SSO 不让进；数据不删）。
 *    status = NONE 是否锁定可配（BRIDGE_PLAN_LOCK_NONE，默认按契约锁定）
 *  - seats：成员席位上限，OrgSyncService 新增成员时校验；null 不限（用津点云自己的套餐档兜底）
 *  - 到期判定以对方推送的 status 为准，这里不按 endAt 自己提前锁
 */
final class TenantPlanService
{
    public const LOCK_SNAPSHOT_MISSING = 'PLAN_SNAPSHOT_MISSING';

    public function __construct(
        private readonly bool $lockOnNone = true,
        /** 已绑定但从没收到过快照，超过这么多天按锁定处理；0 = 不启用（审计 Z-097） */
        private readonly int $missingLockDays = 3,
    ) {}

    /**
     * 一家已绑定企业当前是否锁定。SSO 落地和网关只读守卫（/internal/tenant-plan）都用这一个判断，免得两处口径不一致。
     *
     * 原来「没收到快照 = 未知 = 不锁」：自助开通之后对端只要不推 TENANT_PLAN，企业就一直不受套餐约束。
     * 现在给一个宽限期（绑定后 missingLockDays 天），过期仍没有快照就锁，对端推来 ACTIVE 快照即自动解开。
     *
     * @return array{locked: bool, reason: ?string, message: ?string}
     */
    public function lockFor(BridgeTenant $tenant, ?BridgeTenantPlan $plan): array
    {
        if ($tenant->status !== 'active') {
            return ['locked' => false, 'reason' => null, 'message' => null];
        }
        if ($plan !== null) {
            return $plan->locked
                ? ['locked' => true, 'reason' => $plan->lock_reason, 'message' => $plan->lockMessage()]
                : ['locked' => false, 'reason' => null, 'message' => null];
        }
        if ($this->missingLockDays > 0 && $tenant->created_at !== null
            && $tenant->created_at->lt(now()->subDays($this->missingLockDays))) {
            return [
                'locked' => true,
                'reason' => self::LOCK_SNAPSHOT_MISSING,
                'message' => '尚未收到普惠智巡下发的套餐信息，暂时只读；请在普惠智巡确认套餐已开通后重试',
            ];
        }

        return ['locked' => false, 'reason' => null, 'message' => null];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{applied: bool, reason?: string, plan: array<string, mixed>}
     */
    public function apply(BridgeTenant $tenant, array $data, string $eventId): array
    {
        $companyId = (int) $tenant->company_id;
        $snapshotAt = self::time(Payload::strOrNull($data, ['snapshotAt', 'snapshot_at'])) ?? CarbonImmutable::now();

        $row = BridgeTenantPlan::forCompany($companyId) ?? new BridgeTenantPlan(['company_id' => $companyId]);
        if ($row->exists && $row->snapshot_at !== null && $snapshotAt->lt($row->snapshot_at)) {
            Log::info('bridge.tenant_plan_stale', ['company_id' => $companyId, 'event_id' => $eventId,
                'incoming' => $snapshotAt->toDateTimeString(), 'applied' => $row->snapshot_at->toDateTimeString()]);

            return ['applied' => false, 'reason' => 'STALE_SNAPSHOT', 'plan' => $row->toView()];
        }

        $status = strtoupper(Payload::str($data, ['status', 'planStatus', 'plan_status'])) ?: BridgeTenantPlan::STATUS_NONE;
        $lowcode = Payload::get($data, ['lowcodeEnabled', 'lowcode_enabled']);
        $lowcodeEnabled = $lowcode === null ? true : filter_var($lowcode, FILTER_VALIDATE_BOOL);
        $seatsRaw = Payload::get($data, ['seats']);
        $seats = is_numeric($seatsRaw) && (int) $seatsRaw >= 0 ? (int) $seatsRaw : null;
        $quotas = Payload::get($data, ['quotas']);
        $quotas = is_array($quotas) ? $quotas : null;
        if ($seats === null && is_array($quotas) && is_numeric($quotas['EXT_LOWCODE_SEATS'] ?? null)) {
            $seats = max(0, (int) $quotas['EXT_LOWCODE_SEATS']);
        }
        $tier = Payload::int($data, ['tierLevel', 'tier_level'], 0);

        [$locked, $reason] = $this->lockState($status, $lowcodeEnabled);
        $wasLocked = $row->exists && (bool) $row->locked;

        $row->fill([
            'yh_tenant' => mb_substr((string) $tenant->yh_tenant, 0, 64),
            'partner_no' => self::cut(Payload::strOrNull($data, ['partnerNo', 'partner_no']), 64),
            'plan_code' => self::cut(Payload::strOrNull($data, ['planCode', 'plan_code']), 64),
            'plan_name' => self::cut(Payload::strOrNull($data, ['planName', 'plan_name']), 128),
            'tier_level' => max(0, min(65535, $tier)),
            'status' => mb_substr($status, 0, 16),
            'start_at' => self::time(Payload::strOrNull($data, ['startAt', 'start_at'])),
            'end_at' => self::time(Payload::strOrNull($data, ['endAt', 'end_at'])),
            'seats' => $seats,
            'quotas_json' => $quotas,
            'lowcode_enabled' => $lowcodeEnabled,
            'entitlement_version' => is_numeric($v = Payload::get($data, ['entitlementVersion', 'entitlement_version'])) ? (int) $v : null,
            'partner_status' => self::cut(Payload::strOrNull($data, ['partnerStatus', 'partner_status']), 16),
            'snapshot_at' => $snapshotAt,
            'locked' => $locked,
            'lock_reason' => $locked ? $reason : null,
            'plan_json' => $data,
            'event_id' => mb_substr($eventId, 0, 96),
            'applied_at' => now(),
        ])->save();

        $tenant->last_event_at = now();
        $tenant->save();

        Log::info('bridge.tenant_plan_applied', ['company_id' => $companyId, 'event_id' => $eventId, 'status' => $status,
            'plan_code' => $row->plan_code, 'seats' => $seats, 'lowcode' => $lowcodeEnabled, 'locked' => $locked,
            'lock_changed' => $wasLocked !== $locked]);

        return ['applied' => true, 'plan' => $row->toView()];
    }

    /** @return array{0: bool, 1: ?string} */
    private function lockState(string $status, bool $lowcodeEnabled): array
    {
        if (! $lowcodeEnabled) {
            return [true, BridgeTenantPlan::LOCK_LOWCODE_DISABLED];
        }

        return match ($status) {
            BridgeTenantPlan::STATUS_ACTIVE => [false, null],
            BridgeTenantPlan::STATUS_EXPIRED => [true, BridgeTenantPlan::LOCK_PLAN_EXPIRED],
            BridgeTenantPlan::STATUS_NONE => [$this->lockOnNone, BridgeTenantPlan::LOCK_PLAN_NONE],
            default => [true, 'PLAN_'.mb_substr($status, 0, 26)],
        };
    }

    private static function time(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private static function cut(?string $value, int $len): ?string
    {
        return $value === null || $value === '' ? null : mb_substr($value, 0, $len);
    }
}
