<?php

namespace App\Modules\Flow\Console;

use App\Modules\Flow\Runtime\Outbox;
use App\Modules\Flow\Runtime\PaymentService;
use App\Modules\Flow\Runtime\TickService;
use Illuminate\Console\Command;

/**
 * 流程定时任务入口（Schedule.php 调度）：
 *   tick     每分钟：到期定时器（超时、提醒、认领释放、缴费过期、等待节点、草稿过期）
 *   outbox   每分钟：重发失败的外发请求（建单、关单、退款）
 *   pay-sync 每 5 分钟：自建订单兜底查单（A 的身份订单由 A 的 poll 兜底）
 */
class FlowRun extends Command
{
    protected $signature = 'partner:flow {job : tick|outbox|pay-sync} {--limit=200}';

    protected $description = '伙伴流程定时任务';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');
        $r = match ((string) $this->argument('job')) {
            'tick' => app(TickService::class)->tick($limit),
            'outbox' => app(Outbox::class)->dispatch(null, $limit),
            'pay-sync' => app(PaymentService::class)->sync($limit),
            default => null,
        };
        if ($r === null) {
            $this->error('未知任务');

            return self::FAILURE;
        }
        $this->line(json_encode($r, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
