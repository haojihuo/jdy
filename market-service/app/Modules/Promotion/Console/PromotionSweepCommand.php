<?php

namespace App\Modules\Promotion\Console;

use App\Modules\Promotion\Services\Promotions;
use Illuminate\Console\Command;

final class PromotionSweepCommand extends Command
{
    protected $signature = 'market:promotion-sweep';

    protected $description = '付费推广：补查已付、未付超时关单、到期开始 / 结束';

    public function handle(Promotions $svc): int
    {
        $this->line(json_encode($svc->sweep()));

        return self::SUCCESS;
    }
}
