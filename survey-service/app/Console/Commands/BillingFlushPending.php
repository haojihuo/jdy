<?php

namespace App\Console\Commands;

use App\Support\Billing\BillingClient;
use Illuminate\Console\Command;

/**
 * 把 billing-service 不可用期间攒下的用量补交上去（契约 D11）。cron 每分钟跑一次：
 *   * * * * *  php artisan billing:flush-pending
 */
class BillingFlushPending extends Command
{
    protected $signature = 'billing:flush-pending {--limit=200 : 一次最多补交多少笔}';

    protected $description = '补交 billing 不可用期间记下的用量';

    public function handle(BillingClient $billing): int
    {
        if (! $billing->enabled()) {
            $this->line('billing 接入没开（BILLING_ENABLED / BILLING_URL / BILLING_INTERNAL_TOKEN），跳过');

            return self::SUCCESS;
        }
        $out = $billing->flushPending(max(1, (int) $this->option('limit')));
        $this->line("补交 {$out['sent']} 笔，被拒 {$out['rejected']} 笔，还在等 {$out['waiting']} 笔");

        return self::SUCCESS;
    }
}
