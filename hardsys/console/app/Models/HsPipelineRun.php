<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HsPipelineRun extends Model
{
    protected $table = 'hs_pipeline_runs';

    protected $guarded = [];

    protected $casts = [
        'system_id' => 'int', 'session_id' => 'int', 'plan_id' => 'int', 'prototype_id' => 'int', 'version_id' => 'int', 'version' => 'int',
        'spec' => 'array', 'stats' => 'array', 'report' => 'array', 'budget' => 'int', 'started_by' => 'int',
        'started_at' => 'datetime', 'finished_at' => 'datetime',
    ];

    /** 步骤顺序（也是 from_step 的合法值） */
    public const STEPS = ['spec', 'backend', 'frontend', 'assemble', 'selfcheck', 'deploy', 'deliver'];

    public const STEP_LABELS = [
        'spec' => '代码规格', 'backend' => '后端代码', 'frontend' => '前端代码', 'assemble' => '装配',
        'selfcheck' => '自检', 'deploy' => '部署沙箱', 'deliver' => '交付版本',
    ];

    /** 正在后台跑（不能再投一个 Job） */
    public const BUSY = ['queued', 'running'];

    /** 自检通过、等管理员确认发布（审计 Z-094）。不在后台跑，但占着这套系统的流水线：要么确认发布，要么取消 / 重跑 */
    public const AWAITING_PUBLISH = 'awaiting_publish';

    /** 还没了结的运行（有它在就不能再新开一次） */
    public const ACTIVE = ['queued', 'running', self::AWAITING_PUBLISH];

    public function steps(): HasMany
    {
        return $this->hasMany(HsPipelineStep::class, 'run_id')->orderBy('seq');
    }

    public function isBusy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** 可以「从这一步重跑」（待确认发布时也可以不发布、改从前面某一步重跑） */
    public function canRerun(): bool
    {
        return in_array($this->status, ['failed', 'stuck', 'cancelled', self::AWAITING_PUBLISH], true);
    }

    /** @param array<string, mixed> $set */
    public function mergeStats(array $set): void
    {
        $this->stats = array_merge((array) ($this->stats ?? []), $set);
        $this->save();
    }

    /** 心跳距今多少秒（没有心跳 = 从 started_at 算） */
    public function heartbeatAgeSeconds(): ?int
    {
        $hb = ($this->stats ?? [])['heartbeat_at'] ?? null;
        $at = is_string($hb) ? strtotime($hb) : ($this->started_at?->getTimestamp());
        if ($at === null || $at === false) {
            return null;
        }

        return max(0, time() - (int) $at);
    }
}
