<?php

namespace App\Modules\Listing\Console;

use App\Modules\Listing\Services\ListingSweep;
use App\Modules\Listing\Services\ReviewPipeline;
use Illuminate\Console\Command;

/** 停住的审核单补做、定时上下架、下架满 30 天还配额、满 180 天归档（每 5 分钟） */
final class ListingSweepCommand extends Command
{
    protected $signature = 'market:listing-sweep';

    protected $description = 'MB：停住的审核单补做、定时上下架、配额释放、自动归档';

    public function handle(ListingSweep $sweep, ReviewPipeline $pipeline): int
    {
        $stuck = $pipeline->reconcile();
        $this->line(json_encode($sweep->run() + ['reviews' => $stuck], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
