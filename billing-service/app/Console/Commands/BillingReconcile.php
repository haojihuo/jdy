<?php

namespace App\Console\Commands;

use App\Billing\Reconciler;
use Illuminate\Console\Command;

/** 每天 01:30：对账（§6）。不平的企业写告警并冻结自动扣费。 */
class BillingReconcile extends Command
{
    protected $signature = 'billing:reconcile {--dry-run : 只检查不写告警、不冻结}';

    protected $description = '对账：钱包流水 = 余额；已完成订单 = 平台收入流水；按量应付 = 已扣 + 待扣';

    public function handle(Reconciler $reconciler): int
    {
        $r = $reconciler->run((bool) $this->option('dry-run'));
        $this->info('checked='.$r['checked'].' mismatches='.count($r['mismatches']));
        foreach ($r['mismatches'] as $cid => $issues) {
            $this->warn('company '.$cid.': '.json_encode($issues, JSON_UNESCAPED_UNICODE));
        }

        foreach ($r['settlement'] ?? [] as $issue) {
            $this->error('settlement: '.json_encode($issue, JSON_UNESCAPED_UNICODE));
        }

        return $r['mismatches'] === [] && empty($r['settlement']) ? self::SUCCESS : 2;
    }
}
