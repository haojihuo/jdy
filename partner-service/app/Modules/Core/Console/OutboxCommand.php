<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\ExitSettlement;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\PartnerLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;

/**
 * 每分钟：重放调 billing 失败的动作（权益同步、礼包、退款）、推进退出结算的资金步骤、重派监听器失败的事件、检查退出中身份能否完成。
 * 四件事互不依赖，一件出错不影响另外两件。
 */
final class OutboxCommand extends Command
{
    protected $signature = 'partner:outbox';

    protected $description = '合作伙伴补偿队列 + 退出结算 + 事件重派';

    public function handle(Outbox $outbox, ExitSettlement $settlement): int
    {
        $out = [];
        $jobs = [
            'outbox' => fn () => $outbox->run(),
            'settlement' => fn () => $settlement->run(),
            'events' => fn () => EventsRetryCommand::retry(),
            // K 包：退出中身份每分钟再判断一次能否 EXITED（事件派发完 / 义务结清 / 资金前三步补跑成功之后）
            'exits' => fn () => ['exited' => DB::table('pt_memberships')->where('status', 'EXITING')->pluck('id')
                ->filter(fn ($id) => app(PartnerLifecycle::class)->tryCompleteExit((int) $id))->count()],
        ];
        foreach ($jobs as $k => $fn) {
            try {
                $out[$k] = $fn();
            } catch (\Throwable $e) {
                report($e);
                $out[$k] = ['error' => $e->getMessage()];
            }
        }
        $this->line(json_encode($out, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
