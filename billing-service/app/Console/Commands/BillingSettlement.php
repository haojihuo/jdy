<?php

namespace App\Console\Commands;

use App\Billing\Market\DebtService;
use App\Billing\Market\MarketOutbox;
use App\Billing\Market\SettlementService;
use App\Billing\Market\StatementService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * 每天一次：伙伴结算（product/15 MH6；M2 §5）。
 *   1. 到期明细 PENDING → DUE；2. 超过确认期的结算单自动确认；3. 到周期日的伙伴出结算单（幂等，同一期只出一张）；
 *   4. 欠款升级（抵扣 N 期没抵完 → 待扣保证金；应收单逾期 → OVERDUE 并通知 partner-service）；5. 顺带发外发消息。
 * 不动钱：付款、扣保证金都要平台两个人在后台操作。--dry-run 只算不写。
 */
class BillingSettlement extends Command
{
    protected $signature = 'billing:settlement {--date=} {--subject=} {--force} {--dry-run}';

    protected $description = '伙伴结算：明细到期、自动确认、出结算单、欠款升级';

    public function handle(SettlementService $items, StatementService $statements, DebtService $debts, MarketOutbox $outbox): int
    {
        $dry = (bool) $this->option('dry-run');
        $lock = Cache::lock('billing:settlement', 1800);
        if (! $dry && ! $lock->get()) {
            $this->line('上一轮还在跑，跳过');

            return self::SUCCESS;
        }
        try {
            $date = $this->option('date') ? Carbon::parse((string) $this->option('date')) : null;
            $subject = $this->option('subject') ? (int) $this->option('subject') : null;
            $due = $dry ? 0 : $items->sweepDue();
            $confirmed = $dry ? 0 : $statements->autoConfirm();
            $gen = $statements->generateAll($date, $subject, (bool) $this->option('force'), $dry);
            $sweep = $dry ? [] : $debts->sweep();
            $out = $dry ? null : $outbox->dispatchLocked(100);
            $this->info('due='.$due.' auto_confirmed='.$confirmed.' generated='.json_encode($gen, JSON_UNESCAPED_UNICODE)
                .' debts='.json_encode($sweep, JSON_UNESCAPED_UNICODE).($out !== null ? " outbox_sent={$out['sent']}" : ''));
        } finally {
            if (! $dry) {
                $lock->release();
            }
        }

        return self::SUCCESS;
    }
}
