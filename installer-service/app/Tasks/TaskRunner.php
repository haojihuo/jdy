<?php

namespace App\Tasks;

use App\Market\Support\PlainError;
use App\Models\Task;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** 执行 / 补偿 / 收尾一条任务（worker 与「只读任务立即执行」共用） */
class TaskRunner
{
    /** 只读、不碰任何租户写的任务可以在接口里立即执行（不必排 worker 队列） */
    public const RUN_NOW_KINDS = ['delegation_snapshot'];

    public function __construct(private readonly TaskRegistry $registry) {}

    /**
     * PENDING → RUNNING（抢不到返回 false）。
     *
     * W1：任务带 lock_company_id 时先拿企业锁（installer_company_locks 一家企业一行）——同一企业同时只跑 1 个写任务，
     * 不同企业、不同通道可以并发。$slot = 跑它的 worker 名额（sandbox#1 / http），被杀后据此判断能不能补偿。
     *
     * XB2（RB2 P1-1）：「拿企业锁 + 改任务状态」放进同一个事务，原子完成——
     *  1. 先 SELECT … FOR UPDATE 锁住任务行，不是 PENDING 就退出（两个 worker 抢同一条任务时输家在这里排队后退出，
     *     不碰锁表，也就不会把赢家的锁删掉）；
     *  2. 再拿企业锁：先 FOR UPDATE 读这家企业的锁行——有行：持有者是自己（只可能是升级前残留）照用，持有者还没结束
     *     （PENDING / RUNNING 都算持有中）就让出，持有者已结束或任务行不在了才按 task_id 条件更新接手；没有行：INSERT IGNORE
     *     插一行，没插进去（并发的另一个 worker 先插了）就让出；
     *  3. 最后改状态。三步同一事务提交，别的 worker 看不到「锁行已插、任务仍 PENDING」的中间态。
     * MySQL 上这个事务用 READ COMMITTED：锁行不存在时不加间隙锁，并发插同一企业不会互相死锁（插不进去的等前一个提交后直接让出）。
     * 失败（含死锁 / 锁等待超时）整体回滚，返回 false，下一轮再抢。
     */
    public function claim(Task $task, ?string $slot = null): bool
    {
        $company = (int) ($task->lock_company_id ?? 0);
        $taskId = (int) $task->id;
        try {
            if (DB::getDriverName() === 'mysql' && DB::transactionLevel() === 0) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'); // 只作用于下一个事务；已在事务里时不能改，沿用外层
            }
            $ok = DB::transaction(function () use ($company, $taskId, $slot): bool {
                $status = DB::table('installer_tasks')->where('id', $taskId)->lockForUpdate()->value('status');
                if ($status !== 'PENDING') {
                    return false;
                }
                if ($company > 0 && ! $this->lockCompany($company, $taskId)) {
                    return false;
                }

                return DB::table('installer_tasks')->where('id', $taskId)->where('status', 'PENDING')
                    ->update(['status' => 'RUNNING', 'started_at' => now(), 'heartbeat_at' => now(), 'attempts' => DB::raw('attempts + 1'), 'worker_slot' => $slot, 'updated_at' => now()]) === 1;
            });
        } catch (QueryException $e) {
            // 死锁 / 锁等待超时是并发抢锁的正常结果，记 info；其它异常照常上报
            in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true) ? Log::info('installer.claim_lock_conflict', ['task_id' => $taskId, 'error' => $e->getMessage()]) : report($e);
            $ok = false;
        }
        $task->refresh();

        return $ok;
    }

    public function run(Task $task): void
    {
        $ctx = new TaskContext($task);
        $ctx->log('开始执行 '.$task->kind, 'info', 'start');
        try {
            [$status, $result] = $this->registry->handler($task->kind)->handle($ctx);
        } catch (Throwable $e) {
            report($e);
            $ctx->log('执行异常：'.$e->getMessage(), 'error', 'exception');
            // 发布任务抛异常时也可能已写了一部分：交给 recover 按补偿记录回滚
            try {
                [$status, $result] = $this->registry->handler($task->kind)->recover($ctx);
                $result = ($result ?? []) + ['exception' => mb_substr(PlainError::say($e->getMessage()), 0, 500)];
            } catch (Throwable $e2) {
                report($e2);
                [$status, $result] = ['COMPENSATE_INCOMPLETE', ['error' => 'RECOVER_FAILED', 'exception' => mb_substr(PlainError::say($e2->getMessage()), 0, 500)]];
            }
        }
        $this->finish($task, (string) $status, (array) $result);
    }

    public function recover(Task $task): void
    {
        $ctx = new TaskContext($task);
        try {
            [$status, $result] = $this->registry->handler($task->kind)->recover($ctx);
        } catch (Throwable $e) {
            report($e);
            [$status, $result] = ['COMPENSATE_INCOMPLETE', ['error' => 'RECOVER_FAILED', 'exception' => mb_substr(PlainError::say($e->getMessage()), 0, 500)]];
        }
        $this->finish($task, (string) $status, (array) $result);
    }

    private function finish(Task $task, string $status, array $result): void
    {
        $task->refresh();
        // 保留执行中已写的结果（如 pre_snapshot），handler 的结果覆盖同名键
        $merged = array_merge((array) $task->result, $result);
        $task->forceFill([
            'status' => $status,
            'result' => $merged,
            'error' => $status === 'SUCCEEDED' ? null : (string) ($merged['error'] ?? $status),
            'progress' => $status === 'SUCCEEDED' ? 100 : (int) $task->progress,
            'finished_at' => now(),
        ])->save();
        $this->unlockCompany((int) $task->id);
        (new TaskContext($task))->log('结束：'.$status, $status === 'SUCCEEDED' ? 'info' : 'error', 'finish');
    }

    /** 只在 claim() 的事务里调用（任务行已 FOR UPDATE 锁住、状态是 PENDING） */
    private function lockCompany(int $companyId, int $taskId): bool
    {
        $holder = DB::table('installer_company_locks')->where('company_id', $companyId)->lockForUpdate()->value('task_id');
        if ($holder === null) {
            // 没有锁行：插一行；并发的另一个 worker 先插了（插入数 0）就让出
            return DB::table('installer_company_locks')->insertOrIgnore(['company_id' => $companyId, 'task_id' => $taskId, 'locked_at' => now()]) === 1;
        }
        if ((int) $holder === $taskId) {
            return true;
        }
        $status = DB::table('installer_tasks')->where('id', (int) $holder)->value('status');
        if ($status !== null && ! in_array($status, Task::FINAL, true)) {
            return false; // 持有者还在排队（PENDING）或在跑：都算持有中
        }
        // 持有者已结束（或任务行不在了）却没释放：按原持有者条件更新接手，并发时只有一个成功
        return DB::table('installer_company_locks')->where('company_id', $companyId)->where('task_id', (int) $holder)
            ->update(['task_id' => $taskId, 'locked_at' => now()]) === 1;
    }

    /** 只删自己持有的那把锁（task_id 匹配），不按企业盲删 */
    private function unlockCompany(int $taskId): void
    {
        DB::table('installer_company_locks')->where('task_id', $taskId)->delete();
    }
}
