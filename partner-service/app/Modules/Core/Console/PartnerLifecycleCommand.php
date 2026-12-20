<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\LifecycleRunner;
use Illuminate\Console\Command;

/** 每天 00:20（北京时间）：提醒、自动续费、到期 → 宽限 → 暂停 → 停用 → 退出、保证金复查、礼包释放、退出结算推进 */
final class PartnerLifecycleCommand extends Command
{
    protected $signature = 'partner:lifecycle';

    protected $description = '合作伙伴身份生命周期日跑（P1 §5）';

    public function handle(LifecycleRunner $runner): int
    {
        $this->line(json_encode($runner->run(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
