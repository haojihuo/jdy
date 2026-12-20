<?php

namespace App\Console\Commands;

use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\TriggerScanner;
use App\Docgen\Generate\JobRunner;
use App\Docgen\Merge\FollowRunner;
use App\Docgen\Rules\LockSync;
use App\Docgen\Writeback\SnapshotSync;
use App\Docgen\Writeback\WritebackRunner;
use Illuminate\Console\Command;
use Throwable;

/**
 * 生成任务的 worker。队列就是 dg_jobs 表，没有用 Laravel 的队列：
 * 任务要按企业限并发、要能在 worker 中途没了以后接着做，直接认领表里的行更好管。
 *
 * 由 cron 每分钟拉起一次（flock 保证同一个槽位只有一个在跑），跑满 --seconds 自己退出，
 * 下一分钟再起；代码更新后最多一分钟用上新的。
 *
 * 同一个进程里还做自动生成的两步：隔几秒问一次「最近结束的审批流程」（TriggerScanner），
 * 把该触发的排成生成任务（TriggerRunner）；排出来的任务和手工点出来的任务一样由下面认领、执行。
 * 还有回写（WritebackRunner）：目标单据生成出来 / 流程结束时登记的回写，在这里一条一条写到上游单据上。
 */
class DocgenWork extends Command
{
    protected $signature = 'docgen:work {--seconds=55 : 跑多久退出} {--once : 只做一个任务就退出}';

    protected $description = '认领并执行单据生成任务';

    public function handle(
        JobRunner $runner, LockSync $locks, TriggerScanner $scanner, TriggerRunner $triggers, WritebackRunner $writebacks,
        FollowRunner $follows, SnapshotSync $snapshots,
    ): int {
        $deadline = microtime(true) + max(1, (int) $this->option('seconds'));
        // 「目标栏目只能由程序生成」的对账：到时间了才做，做不成不影响生成任务
        try {
            $synced = $locks->reconcileIfDue();
            if ($synced !== null) {
                $this->line(sprintf('[%s] column locks reconciled: %s', now()->format('H:i:s'), $synced ? 'ok' : 'failed'));
            }
        } catch (Throwable $e) {
            report($e);
        }
        do {
            // 自动生成：到时间了问一轮「最近结束的流程」，再把等处理的触发排成任务。出错不影响手工生成的任务。
            try {
                $added = $scanner->scanIfDue();
                if ($added !== null && $added > 0) {
                    $this->line(sprintf('[%s] auto: %d new trigger(s)', now()->format('H:i:s'), $added));
                }
                for ($n = 0; $n < 20 && ($trigger = $triggers->claim()) !== null; $n++) {
                    $triggers->run($trigger);
                    $this->line(sprintf('[%s] trigger %d (company %d)', now()->format('H:i:s'), $trigger->id, $trigger->company_id));
                }
            } catch (Throwable $e) {
                report($e);
            }
            // 回写：把登记好的（单据生成出来时登记的、上面那一轮问出来的）一条一条写到上游单据上。出错不影响生成任务。
            try {
                for ($n = 0; $n < 20 && ($writeback = $writebacks->claim()) !== null; $n++) {
                    $writebacks->run($writeback);
                    $this->line(sprintf('[%s] writeback %d (company %d)', now()->format('H:i:s'), $writeback->id, $writeback->company_id));
                }
            } catch (Throwable $e) {
                report($e);
            }
            // 跟随来源：来源单据被回写以后，并单出来的单据里它那一行跟着更新。排在回写后面：这一轮刚写完的马上就跟上。
            try {
                for ($n = 0; $n < 20 && ($follow = $follows->claim()) !== null; $n++) {
                    $follows->run($follow);
                    $this->line(sprintf('[%s] follow %d (company %d)', now()->format('H:i:s'), $follow->id, $follow->company_id));
                }
            } catch (Throwable $e) {
                report($e);
            }
            // 回写以后同步审批实例里存的那份单据内容：当场没同步成的在这里补
            try {
                for ($n = 0; $n < 20 && ($sync = $snapshots->claim()) !== null; $n++) {
                    $snapshots->run($sync);
                }
            } catch (Throwable $e) {
                report($e);
            }
            $job = $runner->claim();
            if ($job === null) {
                if ($this->option('once')) {
                    break;
                }
                usleep(700_000);

                continue;
            }
            $this->line(sprintf('[%s] job %d (company %d)', now()->format('H:i:s'), $job->id, $job->company_id));
            $runner->run($job);
            if ($this->option('once')) {
                break;
            }
        } while (microtime(true) < $deadline);

        return self::SUCCESS;
    }
}
