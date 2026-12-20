<?php

namespace App\Modules\Pricing\Console;

use App\Modules\Pricing\Services\PricingSweep;
use Illuminate\Console\Command;

/** 定价规则到点生效 + 越界商品标记 / 暂停 / 恢复（每 10 分钟） */
final class PricingSweepCommand extends Command
{
    protected $signature = 'market:pricing-sweep';

    protected $description = 'MB：定价规则生效切换与越界商品处理';

    public function handle(PricingSweep $sweep): int
    {
        $this->line(json_encode($sweep->run(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
