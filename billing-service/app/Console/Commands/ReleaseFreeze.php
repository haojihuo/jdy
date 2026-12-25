<?php

namespace App\Console\Commands;

use App\Billing\Release\ReleaseBatches;
use App\Billing\Release\Switches;
use Illuminate\Console\Command;

/** 每天 09:30（北京时间）：把过了缓冲期的企业冻结。数据不动，续费马上恢复。不带 --execute 只列清单。 */
class ReleaseFreeze extends Command
{
    protected $signature = 'release:freeze {--execute : 真的冻结；不带只列清单}';

    protected $description = '到期缓冲：到日冻结';

    public function handle(ReleaseBatches $batches): int
    {
        if (! Switches::enabled()) {
            $this->info('没有开启（JDY2_RELEASE_ENABLED），什么都没做');

            return self::SUCCESS;
        }
        $this->line((string) json_encode($batches->freeze((bool) $this->option('execute')), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
