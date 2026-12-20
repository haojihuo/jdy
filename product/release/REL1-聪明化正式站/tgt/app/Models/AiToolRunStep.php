<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 工作流方式的一次运行里，走到的每个节点一行。inputs 是摘要（文字截断、图片只记张数），不存原图原文 */
class AiToolRunStep extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $table = 'ai_tool_run_steps';

    protected $fillable = [
        'run_id', 'seq', 'node_id', 'node_type', 'node_name', 'status', 'model', 'points', 'duration_ms', 'inputs', 'outputs', 'error',
    ];

    protected $casts = [
        'run_id' => 'integer',
        'seq' => 'integer',
        'points' => 'float',
        'duration_ms' => 'integer',
        'inputs' => 'array',
        'outputs' => 'array',
    ];

    /**
     * 一次运行的步骤，按执行顺序（给前端的执行过程 / 进度条）。
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(int $runId): array
    {
        return self::query()->where('run_id', $runId)->orderBy('seq')->get()->map(static fn (self $s): array => [
            'seq' => (int) $s->seq,
            'node_id' => $s->node_id,
            'node_type' => $s->node_type,
            'node_name' => $s->node_name,
            'status' => $s->status,
            'model' => $s->model,
            'points' => (float) $s->points,
            'duration_ms' => (int) $s->duration_ms,
            'inputs' => (object) ($s->inputs ?? []),
            'outputs' => (object) ($s->outputs ?? []),
            'error' => $s->error,
        ])->all();
    }
}
