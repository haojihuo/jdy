<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/** 定时器（P2 §4.5）：SLA 提醒、超时、等待到期、缴费到期、认领自动释放、草稿过期。由 partner:flow-tick 每分钟扫。 */
class Timers
{
    public function add(int $instanceId, ?int $runId, string $kind, \DateTimeInterface $fireAt, array $payload = [], ?int $taskId = null): int
    {
        return (int) DB::table('pf_timers')->insertGetId([
            'instance_id' => $instanceId, 'node_run_id' => $runId, 'task_id' => $taskId, 'kind' => $kind,
            'fire_at' => $fireAt, 'payload' => J::enc($payload), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 节点离开时删除未触发的定时器 */
    public function cancelRun(int $runId): void
    {
        DB::table('pf_timers')->where('node_run_id', $runId)->whereNull('fired_at')->whereNull('cancelled_at')->update(['cancelled_at' => now(), 'updated_at' => now()]);
    }

    public function cancelTask(int $taskId, ?string $kind = null): void
    {
        $q = DB::table('pf_timers')->where('task_id', $taskId)->whereNull('fired_at')->whereNull('cancelled_at');
        if ($kind !== null) {
            $q->where('kind', $kind);
        }
        $q->update(['cancelled_at' => now(), 'updated_at' => now()]);
    }

    public function cancelInstance(int $instanceId, ?array $kinds = null): void
    {
        $q = DB::table('pf_timers')->where('instance_id', $instanceId)->whereNull('fired_at')->whereNull('cancelled_at');
        if ($kinds !== null) {
            $q->whereIn('kind', $kinds);
        }
        $q->update(['cancelled_at' => now(), 'updated_at' => now()]);
    }

    /** 挂起：记下剩余时间后取消；恢复时按剩余时间重建（计时器暂停） */
    public function pauseInstance(int $instanceId): void
    {
        foreach (DB::table('pf_timers')->where('instance_id', $instanceId)->whereNull('fired_at')->whereNull('cancelled_at')->where('kind', '!=', 'draft_expire')->get() as $t) {
            $p = J::dec($t->payload);
            $p['__remaining'] = max(60, strtotime((string) $t->fire_at) - time());
            $p['__paused'] = true;
            DB::table('pf_timers')->where('id', $t->id)->update(['cancelled_at' => now(), 'payload' => J::enc($p), 'updated_at' => now()]);
        }
    }

    public function resumeInstance(int $instanceId): void
    {
        foreach (DB::table('pf_timers')->where('instance_id', $instanceId)->whereNull('fired_at')->whereNotNull('cancelled_at')->get() as $t) {
            $p = J::dec($t->payload);
            if (empty($p['__paused'])) {
                continue;
            }
            $remain = (int) $p['__remaining'];
            unset($p['__paused'], $p['__remaining']);
            DB::table('pf_timers')->where('id', $t->id)->update(['fired_at' => now(), 'payload' => J::enc($p + ['__resumed' => true])]);
            $this->add((int) $t->instance_id, $t->node_run_id ? (int) $t->node_run_id : null, $t->kind, now()->addSeconds($remain), $p, $t->task_id ? (int) $t->task_id : null);
        }
    }
}
