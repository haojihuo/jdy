<?php

namespace App\Tasks;

use App\Market\Support\PlainError;
use App\Models\Task;
use App\Support\SafeLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** 任务执行上下文：写进度日志（GET tasks/{id}?after_seq= 增量读）、心跳、进度百分比、补偿记录逐步落库 */
final class TaskContext
{
    public function __construct(public readonly Task $task) {}

    public function log(string $msg, string $level = 'info', ?string $step = null): void
    {
        // 任务记录客户看得到：不写程序原文和内部地址。服务日志里也只留错误编码，原文可能带客户内容
        $raw = $msg;
        $msg = PlainError::say($raw);
        if ($msg !== $raw) {
            Log::warning('installer.task_raw_error', ['task_id' => $this->task->id, 'kind' => $this->task->kind, 'step' => $step, 'codes' => SafeLog::codes($raw)]);
        }
        DB::transaction(function () use ($msg, $level, $step) {
            $t = Task::query()->lockForUpdate()->find($this->task->id);
            $seq = (int) $t->next_seq;
            DB::table('installer_task_logs')->insert(['task_id' => $t->id, 'seq' => $seq, 'level' => $level, 'step' => $step, 'msg' => mb_substr($msg, 0, 2000), 'created_at' => now()]);
            $t->forceFill(['next_seq' => $seq + 1, 'heartbeat_at' => now()])->save();
        });
    }

    public function progress(int $pct, ?string $msg = null): void
    {
        $this->task->forceFill(['progress' => max(0, min(100, $pct)), 'heartbeat_at' => now()])->save();
        if ($msg !== null) {
            $this->log($msg, 'info', 'progress');
        }
    }

    /** @param list<array<string, mixed>> $journal */
    public function saveJournal(array $journal): void
    {
        $this->task->forceFill(['journal_json' => json_encode($journal, JSON_UNESCAPED_UNICODE), 'heartbeat_at' => now()])->save();
    }
}
