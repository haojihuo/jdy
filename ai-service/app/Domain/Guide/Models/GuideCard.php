<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

/** 确认卡。状态只能由 CardStore::move() 改（条件更新）。 */
class GuideCard extends Model
{
    /** 不会再变的状态 */
    public const FINAL = ['done', 'failed', 'rejected', 'review_rejected', 'withdrawn', 'expired', 'stale'];

    protected $table = 'ai_guide_cards';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer', 'session_id' => 'integer', 'turn_id' => 'integer', 'user_id' => 'integer', 'staff_id' => 'integer',
        'step' => 'integer', 'steps' => 'integer', 'level' => 'integer', 'version' => 'integer', 'reviewer_id' => 'integer', 'reviewer_staff_id' => 'integer',
        'before' => 'array', 'after' => 'array', 'view' => 'array', 'result' => 'array',
        'review_at' => 'datetime', 'reviewed_at' => 'datetime', 'expires_at' => 'datetime', 'decided_at' => 'datetime', 'sent_at' => 'datetime',
    ];

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }
}
