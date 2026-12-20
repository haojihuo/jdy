<?php

namespace App\Console\Commands;

use App\Billing\Commission\CommissionService;
use App\Billing\Commission\CommissionStatementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 推广佣金（服务商体系 V2 · N2，product/20 V1 / V2）。
 *   billing:commission run          每 5 分钟：查归属补计提（partner 不通时退避重试）、冷静期满 PENDING → DUE；
 *                                   每月 1 号之后若上月账单还没出（cron 漏跑），顺带补出（幂等）
 *   billing:commission statements   每月 1 号：出上月账单（--period=YYYY-MM 指定账期，--subject= 只出一个伙伴，--dry-run 只算不写）
 * 不动钱：入钱包要平台两个人在后台审核。
 */
class BillingCommission extends Command
{
    protected $signature = 'billing:commission {action=run : run | statements} {--period=} {--subject=} {--dry-run}';

    protected $description = '推广佣金：补计提、冷静期到期、出月度账单';

    public function handle(CommissionService $commission, CommissionStatementService $statements): int
    {
        $action = (string) $this->argument('action');
        $dry = (bool) $this->option('dry-run');
        if (! in_array($action, ['run', 'statements'], true)) {
            $this->error('action 只能是 run 或 statements');

            return self::FAILURE;
        }
        $lock = Cache::lock('billing:commission', 1800);
        if (! $dry && ! $lock->get()) {
            $this->line('上一轮还在跑，跳过');

            return self::SUCCESS;
        }
        try {
            if ($action === 'run') {
                $p = $commission->processPending(500);
                $due = $commission->sweepDue();
                $period = CommissionStatementService::lastPeriod();
                $catchUp = null;
                // 上月账单没出过（月初 cron 漏跑）就补：有可出账的明细且这个账期一张账单都没有
                if (! DB::table('commission_statements')->where('period', $period)->exists()) {
                    $catchUp = $statements->generate($period);
                }
                $this->info('accrual='.json_encode($p).' due='.$due.($catchUp !== null ? ' statements='.$catchUp['generated'] : ''));

                return self::SUCCESS;
            }
            $period = $this->option('period') ? (string) $this->option('period') : CommissionStatementService::lastPeriod();
            $subject = $this->option('subject') ? (int) $this->option('subject') : null;
            if (! $dry) {
                $commission->processPending(500);
                $commission->sweepDue();
            }
            $r = $statements->generate($period, $subject, $dry);
            $this->info('period='.$r['period'].' generated='.$r['generated'].' skipped='.$r['skipped'].($dry ? ' '.json_encode($r['statements'], JSON_UNESCAPED_UNICODE) : ''));
        } finally {
            if (! $dry) {
                $lock->release();
            }
        }

        return self::SUCCESS;
    }
}
