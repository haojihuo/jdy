<?php

namespace App\Modules\Sandbox\Listeners;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Sandbox\Services\SandboxService;

/**
 * A.md：身份申请退出（membership.exit_requested）时各模块登记在途义务。
 * 沙箱这边只有一种：发布 / 回滚任务正在跑（生产配置正在变）——必须跑完才能 EXITED；任务结束时 SandboxService::sync 结清。
 * 委托单本身的义务由 F 登记（委托结束后沙箱保留 30 天再销毁是平台清理，不算伙伴义务）。幂等（A 会重派）。
 */
class ExitObligationListener
{
    public function handle(PartnerEvent $e): void
    {
        if ($e->type === 'membership.exit_requested') {
            app(SandboxService::class)->registerExitObligations((int) ($e->payload['membership_id'] ?? 0));
        }
    }
}
