<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiReport extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    protected $table = 'ai_reports';

    protected $fillable = [
        'company_id',
        'user_id',
        'system_app_id',
        'session_id',
        'title',
        'prompt',
        'status',
        'structure',
        'markdown',
        'steps',
        'evidence',
        'docx_path',
        'token_usage',
        'duration_ms',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'system_app_id' => 'integer',
        'session_id' => 'integer',
        'structure' => 'array',
        'steps' => 'array',
        'evidence' => 'array',
        'token_usage' => 'array',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_DONE, self::STATUS_FAILED], true);
    }
}
