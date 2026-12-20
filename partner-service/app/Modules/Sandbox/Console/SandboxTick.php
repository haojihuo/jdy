<?php

namespace App\Modules\Sandbox\Console;

use App\Modules\Sandbox\Services\ResidualService;
use App\Modules\Sandbox\Services\SandboxService;
use Illuminate\Console\Command;

/** 每分钟：同步在途的克隆 / 发布 / 回滚任务；补 billing 别名；委托结束满 30 天的沙箱销毁；残留清理任务落结果、收平台放弃的发布（W1） */
class SandboxTick extends Command
{
    protected $signature = 'sandbox:tick';

    protected $description = '沙箱：同步安装器任务、销毁到期沙箱（G 包）';

    public function handle(SandboxService $svc, ResidualService $residuals): int
    {
        $r = $svc->tick();
        $n = $residuals->tick();
        $this->line('synced='.$r['synced'].' destroyed='.$r['destroyed'].' residual_tasks='.$n);

        return self::SUCCESS;
    }
}
