<?php

namespace App\SiteDomain\Console;

use App\SiteDomain\Services\Keeper;
use Illuminate\Console\Command;

class Tick extends Command
{
    protected $signature = 'site-domain:tick';

    protected $description = '官网自有域名：推进绑定、每日复查、证书与密钥提醒、流量采集、官网机清单';

    public function handle(Keeper $keeper): int
    {
        $r = $keeper->tick();
        $this->line('domains='.$r['domains'].' rerendered='.$r['rerendered']);

        return self::SUCCESS;
    }
}
