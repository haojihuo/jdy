<?php

namespace App\Console\Commands;

use App\Billing\Release\Export\ExportRunner;
use Illuminate\Console\Command;

/** 做客户整包导出（契约 67 §18）。每 5 分钟由 release-export.sh 调一次，一轮最长 2 小时；同时只会有一个在跑。 */
class ReleaseExportRun extends Command
{
    protected $signature = 'release:export-run {--seconds=7200 : 这一轮最长多少秒}';

    protected $description = '客户整包导出：接着做没做完的，清理过期的';

    public function handle(ExportRunner $runner): int
    {
        $this->line(date('Y-m-d H:i:s').' release:export-run '.$runner->run(max(10, min(7200, (int) $this->option('seconds')))));

        return self::SUCCESS;
    }
}
