<?php

namespace App\Console\Commands;

use App\Billing\PageBilling;
use Illuminate\Console\Command;

/**
 * 每晚把本服务占的存量报给 billing-service（契约 §5.2 /stock-report，用于展示和对账）。cron：
 *   40 2 * * *  php artisan billing:stock-report
 */
class BillingStockReport extends Command
{
    protected $signature = 'billing:stock-report';

    protected $description = '上报自定义页面数和存储占用（MB）给 billing';

    public function handle(PageBilling $billing): int
    {
        if (! $billing->client()->enabled()) {
            $this->line('billing 接入没开，跳过');

            return self::SUCCESS;
        }
        $this->line('报了 '.$billing->reportStock().' 家企业');

        return self::SUCCESS;
    }
}
