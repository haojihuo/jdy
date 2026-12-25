<?php

namespace App\Console\Commands;

use App\Billing\Release\ReleaseBatches;
use App\Billing\Release\ReleaseGates;
use App\Billing\Release\Switches;
use Illuminate\Console\Command;

/** 每天 04:00（北京时间）：出一批待清除名单，等平台双人批准。只写名单，不删数据；真正清除的程序在第三期。 */
class ReleasePlanBatch extends Command
{
    protected $signature = 'release:plan-batch';

    protected $description = '到期缓冲：出待清除名单（不删数据）';

    public function handle(ReleaseBatches $batches, ReleaseGates $gates): int
    {
        if (! Switches::freeze()) {
            $this->info('冻结没有开启，什么都没做');

            return self::SUCCESS;
        }
        $this->line((string) json_encode($batches->planPurge() + ['gates_missing' => $gates->missing()], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
