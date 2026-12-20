<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 租户套餐快照（契约 v1.2 §4.5 TENANT_PLAN），一租户一行。
 */
class BridgeTenantPlan extends Model
{
    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_EXPIRED = 'EXPIRED';

    public const STATUS_NONE = 'NONE';

    public const LOCK_LOWCODE_DISABLED = 'LOWCODE_DISABLED';

    public const LOCK_PLAN_EXPIRED = 'PLAN_EXPIRED';

    public const LOCK_PLAN_NONE = 'PLAN_NONE';

    protected $table = 'bridge_tenant_plan';

    protected $guarded = [];

    protected $casts = [
        'company_id' => 'integer',
        'tier_level' => 'integer',
        'seats' => 'integer',
        'entitlement_version' => 'integer',
        'lowcode_enabled' => 'boolean',
        'locked' => 'boolean',
        'quotas_json' => 'array',
        'plan_json' => 'array',
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'snapshot_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    public static function forCompany(int $companyId): ?self
    {
        return $companyId > 0 ? self::query()->where('company_id', $companyId)->first() : null;
    }

    /** 给人看的锁定原因（SSO 落地页 / 网关只读提示用） */
    public function lockMessage(): string
    {
        return match ($this->lock_reason) {
            self::LOCK_LOWCODE_DISABLED => '机构当前未开通「AI 业务系统搭建」能力（角色包已收回、到期或冻结），请在普惠智巡续费 / 开通后再进入',
            self::LOCK_PLAN_EXPIRED => '机构套餐已到期，请在普惠智巡续费后再进入',
            self::LOCK_PLAN_NONE => '机构尚未购买含「AI 业务系统搭建」能力的套餐，请在普惠智巡购买后再进入',
            default => '机构套餐当前不可用（'.$this->status.'），请在普惠智巡处理后再进入',
        };
    }

    /** @return array<string, mixed> 对外（网关 / admin）视图，不含原文 */
    public function toView(): array
    {
        return [
            'partner_no' => $this->partner_no,
            'plan_code' => $this->plan_code,
            'plan_name' => $this->plan_name,
            'tier_level' => (int) $this->tier_level,
            'status' => (string) $this->status,
            'start_at' => $this->start_at?->toDateTimeString(),
            'end_at' => $this->end_at?->toDateTimeString(),
            'seats' => $this->seats,
            'quotas' => is_array($this->quotas_json) ? $this->quotas_json : (object) [],
            'lowcode_enabled' => (bool) $this->lowcode_enabled,
            'entitlement_version' => $this->entitlement_version,
            'partner_status' => $this->partner_status,
            'snapshot_at' => $this->snapshot_at?->toDateTimeString(),
            'locked' => (bool) $this->locked,
            'lock_reason' => $this->lock_reason,
            'lock_message' => $this->locked ? $this->lockMessage() : null,
            'applied_at' => $this->applied_at?->toDateTimeString(),
        ];
    }
}
