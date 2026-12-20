<?php

namespace App\Modules\AfterSale\Console;

use App\Modules\AfterSale\Services\AfterSales;
use Illuminate\Console\Command;

final class AfterSaleSweepCommand extends Command
{
    protected $signature = 'market:aftersale-sweep';

    protected $description = '售后超时：伙伴 48h 视为同意、买家 7 天未操作关闭';

    public function handle(AfterSales $svc): int
    {
        $this->line(json_encode($svc->sweep(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
