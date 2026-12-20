<?php

declare(strict_types=1);

namespace Newcube\Nacos\Console;

use Illuminate\Console\Command;
use Newcube\Nacos\NacosInstanceRegistrar;

class NacosHeartbeatCommand extends Command
{
    protected $signature = 'nacos:heartbeat';

    protected $description = 'Send one Nacos heartbeat for ephemeral instance';

    public function handle(NacosInstanceRegistrar $registrar): int
    {
        return $registrar->heartbeat() ? self::SUCCESS : self::FAILURE;
    }
}
