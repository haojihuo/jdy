<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiInsightTurn extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'ai_insight_turns';

    protected $fillable = [
        'session_id',
        'company_id',
        'user_id',
        'question',
        'status',
        'reasoning',
        'answer_md',
        'steps',
        'evidence',
        'verification',
        'intent',
        'follow_ups',
        'messages',
        'token_usage',
        'duration_ms',
        'scope_label',
        'error',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'company_id' => 'integer',
        'user_id' => 'integer',
        'steps' => 'array',
        'evidence' => 'array',
        'verification' => 'array',
        'follow_ups' => 'array',
        'messages' => 'array',
        'token_usage' => 'array',
        'duration_ms' => 'integer',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiInsightSession::class, 'session_id');
    }
}
