<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiToolBatch extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'ai_tool_batches';

    protected $fillable = [
        'company_id', 'user_id', 'tool_id', 'tool_version', 'status',
        'total', 'done', 'succeeded_count', 'failed_count', 'points',
        'context', 'error', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'tool_id' => 'integer',
        'tool_version' => 'integer',
        'total' => 'integer',
        'done' => 'integer',
        'succeeded_count' => 'integer',
        'failed_count' => 'integer',
        'points' => 'float',
        'context' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** @return HasMany<AiToolBatchItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(AiToolBatchItem::class, 'batch_id')->orderBy('seq');
    }
}
