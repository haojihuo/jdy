<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Tasks\LaneLocks;
use App\Tasks\TaskRegistry;
use App\Tasks\TaskRunner;
use Illuminate\Console\Command;

/**
 * 安装器 worker。
 *
 * 第一批：cron 每分钟起一次（外层 $JDY2_ROOT/run/installer-work.lock 由 25 生成的包装脚本 flock），单实例跑全部任务。
 * 第二批（W1）：分通道（lane）并发——
 *   installer:work --lane=sandbox   只跑这个通道；名额（config installer.lanes）用完就退出。建任务的接口建完立即在后台拉起它
 *                                   （App\Tasks\Dispatcher），发布不再等下一分钟的 cron。
 *   installer:work                  不带 --lane = cron 兜底：仍先拿第一批的单实例锁（行为、日志、退出方式不变），
 *                                   然后按通道轮流取任务；每个通道都要先拿到该通道的空名额才取，所以不会超过各通道的并发上限。
 * 两种方式都遵守「同一企业同时只跑 1 个写任务」（TaskRunner::claim 的企业锁）。
 *
 * 被杀后的补偿：RUNNING 任务所在名额的锁拿得到 = 原 worker 已死 → 按任务类型补偿（发布 → 自动回滚）。
 * 只读任务（delegation_snapshot）可能正在接口里立即执行（名额 http），按心跳超时（installer.worker.stale_seconds）才判定为中断。
 */
class InstallerWork extends Command
{
    protected $signature = 'installer:work {--lane= : 只跑这个通道} {--once : 只处理一个任务就退出} {--max-seconds= : 覆盖最长运行秒数}';

    protected $description = '执行安装器任务队列（分通道；不带 --lane 时为 cron 兜底的单实例）';

    private LaneLocks $locks;

    public function handle(TaskRunner $runner, TaskRegistry $registry): int
    {
        $this->locks = new LaneLocks();
        $lanes = $registry->lanes();
        $only = $this->option('lane');
        if ($only !== null && $only !== '' && ! isset($lanes[$only])) {
            $this->error('没有这个通道：'.$only);

            return self::FAILURE;
        }
        $deadline = time() + (int) ($this->option('max-seconds') ?: config('installer.worker.max_seconds'));

        try {
            if ($only !== null && $only !== '') {
                return $this->laneWorker($runner, (string) $only, $lanes[$only], $deadline);
            }
            if (! $this->locks->tryAcquire(LaneLocks::LEGACY)) {
                $this->line('另一个 installer:work 正在运行');

                return self::SUCCESS;
            }
            $this->locks->tryAcquire(LaneLocks::GEN2); // 标明自己是第二代 worker（见 LaneLocks::GEN2）
            $this->recoverDead($runner, $registry);
            do {
                $progressed = false;
                foreach ($lanes as $lane => $workers) {
                    $slot = $this->locks->acquireLane($lane, $workers);
                    if ($slot === null) {
                        continue; // 这个通道的名额都在跑（接口拉起的 worker），它们自己会排空队列
                    }
                    try {
                        $task = $this->next($runner, $lane, $slot);
                        if ($task) {
                            $runner->run($task);
                            $progressed = true;
                        }
                    } finally {
                        $this->locks->release($slot);
                    }
                    if ($progressed && $this->option('once')) {
                        break 2;
                    }
                }
            } while ($progressed && time() < $deadline);
        } finally {
            $this->locks->releaseAll();
        }

        return self::SUCCESS;
    }

    private function laneWorker(TaskRunner $runner, string $lane, int $workers, int $deadline): int
    {
        // XB2（RB2 P2-1）：部署交接窗口——旧代码 worker（只认 installer-work.lock，不认通道名额和企业锁）还在跑时
        // lane worker 不取任务，留给下一分钟的 cron（新代码）接手，避免和旧 worker 并发写同一企业
        if ($this->locks->legacyWorkerAlive()) {
            $this->line('升级前的 installer:work 仍在运行，等它结束后由 cron 接手');

            return self::SUCCESS;
        }
        $slot = $this->locks->acquireLane($lane, $workers);
        if ($slot === null) {
            $this->line('通道 '.$lane.' 的 '.$workers.' 个名额都在运行');

            return self::SUCCESS;
        }
        $this->recoverDead($runner, app(TaskRegistry::class));
        $rechecked = false;
        while (true) {
            $task = $this->next($runner, $lane, $slot);
            if ($task) {
                $rechecked = false;
                $runner->run($task);
                if ($this->option('once') || time() >= $deadline) {
                    break;
                }

                continue;
            }
            // 队列空了：先放名额再看一眼，防止「刚判空、正要退出」时新进来的任务因名额被占而没人拉起，只能等 cron。
            // 只复查一次：剩下的若都是「企业正有写任务在跑」而领不到的，留给 cron 兜底，不在这里空转
            $this->locks->release($slot);
            if ($rechecked || ! $this->hasPending($lane)) {
                break;
            }
            $rechecked = true;
            $slot = $this->locks->acquireLane($lane, $workers);
            if ($slot === null) {
                break; // 别的 worker 接手了
            }
        }

        return self::SUCCESS;
    }

    /** 补偿被杀的 worker 留下的 RUNNING 任务 */
    private function recoverDead(TaskRunner $runner, TaskRegistry $registry): void
    {
        $stale = now()->subSeconds((int) config('installer.worker.stale_seconds'));
        foreach (Task::query()->where('status', 'RUNNING')->orderBy('id')->get() as $task) {
            $slot = (string) ($task->worker_slot ?? '');
            if (in_array($task->kind, TaskRunner::RUN_NOW_KINDS, true) || $slot === LaneLocks::HTTP) {
                // 接口里立即执行的只读任务：只看心跳
                if ($task->heartbeat_at !== null && $task->heartbeat_at->greaterThanOrEqualTo($stale)) {
                    continue;
                }
            } elseif (! $this->locks->isDead($slot !== '' ? $slot : LaneLocks::LEGACY)) {
                continue; // 跑它的 worker 还活着
            }
            $runner->recover($task);
        }
    }

    private function next(TaskRunner $runner, string $lane, string $slot): ?Task
    {
        // 抢不到（被别的 worker / 接口立即执行抢走，或该企业正有写任务在跑）就看下一条
        foreach (Task::query()->where('status', 'PENDING')->where('lane', $lane)->orderBy('id')->limit(50)->get() as $t) {
            if ($runner->claim($t, $slot)) {
                return $t;
            }
        }

        return null;
    }

    private function hasPending(string $lane): bool
    {
        return Task::query()->where('status', 'PENDING')->where('lane', $lane)->exists();
    }
}
