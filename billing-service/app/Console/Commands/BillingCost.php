<?php

namespace App\Console\Commands;

use App\Billing\Cost\CostAlerts;
use App\Billing\Cost\CostCollector;
use App\Billing\Cost\CostDefaults;
use Illuminate\Console\Command;

/**
 * 成本核算器的定时任务（/etc/cron.d/jdy2-billing-cost，北京时间）：
 *   每 10 分钟  billing:cost sync            采集新增成本 → 汇总动作 → 查预警（本月；每月 1–3 号顺带查上月）
 *   每月 1 号 4:00  billing:cost monthly-report  出上月报表（存快照 + 一条「月报已出」提醒）
 * 手动：billing:cost recompute --rate=model:deepseek-flash --from=2026-12-01（改了单价后页面会自动做，这里备用）
 */
class BillingCost extends Command
{
    protected $signature = 'billing:cost {task : sync | alerts | monthly-report | recompute | seed} {--month= : YYYY-MM} {--rate= : 单价键} {--from= : YYYY-MM-DD}';

    protected $description = '成本核算：采集真实成本、核算毛利、预警、月报';

    public function handle(CostCollector $collector, CostAlerts $alerts): int
    {
        $month = $this->option('month') ? str_replace('-', '', (string) $this->option('month')) : null;

        switch ((string) $this->argument('task')) {
            case 'seed':
                CostDefaults::ensure();
                $this->info('defaults ok');

                return self::SUCCESS;
            case 'sync':
                $s = $collector->safeSync();
                $this->info('sync '.json_encode($s, JSON_UNESCAPED_UNICODE));
                if (isset($s['error'])) {
                    return self::FAILURE;
                }
                $n = $alerts->evaluate(now()->format('Ym'));
                if (now()->day <= 3) {
                    $n += $alerts->evaluate(now()->subMonthNoOverflow()->format('Ym'));
                }
                $this->info('alerts '.$n);

                return self::SUCCESS;
            case 'alerts':
                $this->info('alerts '.$alerts->evaluate($month ?? now()->format('Ym')));

                return self::SUCCESS;
            case 'monthly-report':
                $collector->safeSync();
                $ym = $month ?? now()->subMonthNoOverflow()->format('Ym');
                $alerts->evaluate($ym);
                $s = $alerts->monthlyReport($ym);
                $this->info('report '.$ym.' '.json_encode($s['overview'], JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            case 'recompute':
                $rate = (string) $this->option('rate');
                if ($rate === '') {
                    $this->error('要 --rate');

                    return self::INVALID;
                }
                $r = $collector->recomputeRate($rate, (string) ($this->option('from') ?: '2000-01-01'));
                $this->info('recompute '.json_encode($r));

                return self::SUCCESS;
            default:
                $this->error('不认识的任务');

                return self::INVALID;
        }
    }
}
