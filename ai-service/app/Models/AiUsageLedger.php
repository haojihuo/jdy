<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** AI 用量账本一行 = 一次模型调用（见迁移 create_ai_usage_ledger_table） */
class AiUsageLedger extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_usage_ledger';

    protected $fillable = [
        'company_id',
        'user_id',
        'period',
        'scene',
        'ref_type',
        'ref_id',
        'model',
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'cache_hit_tokens',
        'multiplier',
        'points',
        'created_at',
    ];

    /**
     * 每落一行账就交给 billing-service（ai_points）。放在模型钩子上，而不是散在四处记账的地方
     * （UsageRecorder、/internal/usage、OCR、按次计费）：以后再加一处记账也不会漏交。
     */
    protected static function booted(): void
    {
        static::created(static function (self $row): void {
            app(\App\Billing\AiBilling::class)->ledgerCreated($row);
        });
    }

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'ref_id' => 'integer',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'total_tokens' => 'integer',
        'cache_hit_tokens' => 'integer',
        'multiplier' => 'float',
        'points' => 'float',
        'created_at' => 'datetime',
    ];
}
