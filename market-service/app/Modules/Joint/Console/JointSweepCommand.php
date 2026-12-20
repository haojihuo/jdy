<?php

namespace App\Modules\Joint\Console;

use App\Modules\Joint\Services\JointAgreements;
use Illuminate\Console\Command;

final class JointSweepCommand extends Command
{
    protected $signature = 'market:joint-sweep';

    protected $description = '联合组合：退出方 14 天未替换的协议终止、组合下架';

    public function handle(JointAgreements $svc): int
    {
        $this->line(json_encode($svc->sweep()));

        return self::SUCCESS;
    }
}
