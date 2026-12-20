<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 一次工具运行（test / run / batch）。inputs_digest 已脱敏：文本截断、图片只留大小与哈希前缀 */
class AiToolRun extends Model
{
    public const KIND_TEST = 'test';

    public const KIND_RUN = 'run';

    public const KIND_BATCH = 'batch';

    /** 工作流方式的异步运行：已受理、等队列 worker 接手 */
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    protected $table = 'ai_tool_runs';

    protected $fillable = [
        'company_id', 'user_id', 'tool_id', 'tool_version', 'kind', 'status', 'context', 'inputs_digest',
        'outputs', 'accepted', 'model', 'points', 'duration_ms', 'error', 'mode', 'steps_total', 'error_code',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'tool_id' => 'integer',
        'tool_version' => 'integer',
        'context' => 'array',
        'outputs' => 'array',
        'accepted' => 'boolean',
        'points' => 'float',
        'duration_ms' => 'integer',
        'steps_total' => 'integer',
    ];

    /** 这次运行到目前为止记了多少点（模型调用由 UsageRecorder 自动落账，OCR 按次记；都挂在 ref = tool_run / 本记录 id 上） */
    public function ledgerPoints(): float
    {
        return round((float) AiUsageLedger::query()->where('ref_type', 'tool_run')->where('ref_id', $this->id)->sum('points'), 4);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_QUEUED || $this->status === self::STATUS_RUNNING;
    }
}
