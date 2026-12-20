<?php

namespace App\Console\Commands;

use App\Billing\Upstream\UpstreamSync;
use Illuminate\Console\Command;

/**
 * 部署时调：把 billing 的版本写成 rules-service 里同 code 的套餐（配额按 §3），记下上游套餐 id。
 * 幂等（按 code 找，有就更新、没有才建）；上游不可用时只打印、退出码 0（--strict 时返回 1），不挡部署。
 */
class BillingSyncUpstreamPlans extends Command
{
    protected $signature = 'billing:sync-upstream-plans {--dry-run : 只看会做什么} {--strict : 有失败时返回非 0}';

    protected $description = '版本 → rules-service 套餐（同 code），并记下上游套餐 id';

    public function handle(UpstreamSync $sync): int
    {
        $result = $sync->syncPlans((bool) $this->option('dry-run'));
        $failed = false;
        foreach ($result as $code => $r) {
            $line = sprintf('%-9s %-13s plan_id=%s %s', $code, $r['status'], $r['plan_id'] ?? '-', $r['message'] ?? '');
            if (in_array($r['status'], ['FAILED', 'UNAVAILABLE'], true)) {
                $failed = true;
                $this->warn($line);
            } else {
                $this->info($line);
            }
        }

        return ($failed && $this->option('strict')) ? self::FAILURE : self::SUCCESS;
    }
}
