<?php

namespace App\Modules\Service\Console;

use App\Modules\Service\Services\WorkOrders;
use Illuminate\Console\Command;

final class ServiceSweepCommand extends Command
{
    protected $signature = 'market:service-sweep';

    protected $description = '服务工单：接单超时全额退、排期自动启动、里程碑 7 天自动验收、待开通重试委托草稿、补齐结算';

    public function handle(WorkOrders $orders): int
    {
        $this->line(json_encode($orders->sweep()));

        return self::SUCCESS;
    }
}
