<?php

namespace App\Console\Commands;

use App\Billing\Release\ReleaseCases;
use App\Billing\Release\ReleaseGates;
use App\Billing\Release\ReleaseNotices;
use App\Billing\Release\Runtime;
use App\Billing\Release\Switches;
use Illuminate\Console\Command;

/** 每天 09:00（北京时间）：续费的恢复、新到期的开记录、更新挡住原因、发提醒。不冻结、不删数据。重复跑无害。 */
class ReleaseTick extends Command
{
    protected $signature = 'release:tick {--company= : 只看一家}';

    protected $description = '到期缓冲：开记录、恢复、挡住检查、提醒';

    public function handle(ReleaseCases $cases, ReleaseNotices $notices, Runtime $runtime, ReleaseGates $gates): int
    {
        if (! Switches::enabled()) {
            $this->info('没有开启（JDY2_RELEASE_ENABLED），什么都没做');

            return self::SUCCESS;
        }
        $only = $this->option('company') === null ? null : (int) $this->option('company');
        $out = ['recovered' => $cases->recoverPaid($only)];
        if (($gate = $runtime->checkGateway($gates)) !== null) {
            $this->error($gate);
            $out['gateway_alert'] = $gate;
        }
        $alert = $runtime->checkClock();
        if ($alert !== null) {
            $this->error($alert);
            $this->line((string) json_encode($out + ['stopped' => $alert], JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }
        $out += $cases->open($only);
        $cases->refreshHolds($only);
        $out['notices'] = $notices->run($only);
        if ($only === null) {
            $runtime->stamp();
        }
        $this->line((string) json_encode($out, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
