<?php

declare(strict_types=1);

namespace Newcube\Nacos\Console;

use Illuminate\Console\Command;
use Newcube\Nacos\NacosInstanceRegistrar;

class NacosRegisterCommand extends Command
{
    protected $signature = 'nacos:register';

    protected $description = 'Register this instance with Nacos naming service';

    public function handle(NacosInstanceRegistrar $registrar): int
    {
        return $registrar->register() ? self::SUCCESS : self::FAILURE;
    }
}
