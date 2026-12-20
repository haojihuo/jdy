<?php

namespace App\Modules\License\Console;

use App\Modules\License\Services\AutoRenew;
use App\Modules\License\Services\LicenseSweep;
use Illuminate\Console\Command;

final class LicenseSweepCommand extends Command
{
    protected $signature = 'license:sweep {--limit=500}';

    protected $description = '授权状态推进（K15 / C3）、转永久副本（K7）、到期提醒、自动续费';

    public function handle(LicenseSweep $sweep, AutoRenew $autoRenew): int
    {
        $s = $sweep->run((int) $this->option('limit'));
        $a = $autoRenew->sweep();
        $this->line(json_encode(['sweep' => $s, 'auto_renew' => $a], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
