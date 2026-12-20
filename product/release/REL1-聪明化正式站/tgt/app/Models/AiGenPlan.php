<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 计划模式的一份计划（契约 43 · 2.2）：和一版方案一一对应。
 *
 * 查询一律带 company_id + session_id + proposal_id 三个条件，不许只按 proposal_id 查（越权第二道闸）。
 */
class AiGenPlan extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_ABANDONED = 'abandoned';

    public const STATUS_EXPIRED = 'expired';

    public const EXPIRED_SUPERSEDED = 'superseded';

    public const EXPIRED_BASE_CHANGED = 'base_changed';

    public const EXPIRED_OPS_UNAPPLIABLE = 'ops_unappliable';

    public const EXPIRED_TIMEOUT = 'timeout';

    protected $table = 'ai_gen_plans';

    protected $fillable = [
        'company_id',
        'session_id',
        'proposal_id',
        'version',
        'status',
        'expired_reason',
        'base_blueprint_id',
        'base_hash',
        'candidate_json',
        'refs_before_json',
        'refs_after_json',
        'preview_json',
        'preview_hash',
        'preview_version',
        'since_previous_json',
        'resolutions_json',
        'impact_json',
        'platform_refs_json',
        'reconcile_json',
        'applied_blueprint_id',
        'created_by',
        'confirmed_by',
        'confirmed_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'proposal_id' => 'integer',
        'version' => 'integer',
        'base_blueprint_id' => 'integer',
        'refs_before_json' => 'array',
        'refs_after_json' => 'array',
        'preview_json' => 'array',
        'preview_version' => 'integer',
        'since_previous_json' => 'array',
        'resolutions_json' => 'array',
        'impact_json' => 'array',
        'platform_refs_json' => 'array',
        'reconcile_json' => 'array',
        'applied_blueprint_id' => 'integer',
        'created_by' => 'integer',
        'confirmed_by' => 'integer',
        'confirmed_at' => 'datetime',
    ];

    /** 候选蓝图全文不进任何 API 响应、不进日志 */
    protected $hidden = ['candidate_json'];

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED;
    }

    /** @return array<string, mixed>|null */
    public function candidate(): ?array
    {
        $raw = $this->candidate_json;
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }
}
