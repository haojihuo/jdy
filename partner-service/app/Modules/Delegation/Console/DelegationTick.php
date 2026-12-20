<?php

namespace App\Modules\Delegation\Console;

use App\Modules\Delegation\Services\Timers;
use Illuminate\Console\Command;

/** delegation:tick（每分钟）/ delegation:tick --daily（每天：沙箱回收、审计清理） */
class DelegationTick extends Command
{
    protected $signature = 'delegation:tick {--daily}';

    protected $description = '委托单定时规则：接受 / 开工 / 交付超时、验收到期、授权到期收回、沙箱状态轮询、授权同步重试';

    public function handle(Timers $timers): int
    {
        if (! (bool) config('partner.delegation_enabled', false)) {
            // 功能关着也要把「已发出去的授权」收干净：只跑授权到期与同步重试
            $this->line('delegation disabled');
        }
        $r = $this->option('daily') ? $timers->daily() : $timers->tick();
        $this->line(json_encode($r));

        return self::SUCCESS;
    }
}
