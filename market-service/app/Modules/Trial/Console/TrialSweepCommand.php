<?php

namespace App\Modules\Trial\Console;

use App\Modules\Trial\Services\Trials;
use Illuminate\Console\Command;

final class TrialSweepCommand extends Command
{
    protected $signature = 'market:trial-sweep';

    protected $description = '试装：72 小时到期销毁、安装卡住判失败、销毁失败重试';

    public function handle(Trials $svc): int
    {
        $this->line(json_encode($svc->sweep()));

        return self::SUCCESS;
    }
}
