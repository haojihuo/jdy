<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiToolBatchItem extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $table = 'ai_tool_batch_items';

    protected $fillable = [
        'batch_id', 'seq', 'record_id', 'inputs', 'status', 'run_id',
        'outputs', 'confidence', 'evidence', 'warnings', 'must_confirm',
        'points', 'duration_ms', 'error',
    ];

    protected $casts = [
        'batch_id' => 'integer',
        'seq' => 'integer',
        'inputs' => 'array',
        'run_id' => 'integer',
        'outputs' => 'array',
        'confidence' => 'array',
        'evidence' => 'array',
        'warnings' => 'array',
        'must_confirm' => 'boolean',
        'points' => 'float',
        'duration_ms' => 'integer',
    ];

    /** @return BelongsTo<AiToolBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(AiToolBatch::class, 'batch_id');
    }
}
