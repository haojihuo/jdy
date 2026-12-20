<?php

namespace App\Domain\Actions\Handlers;

use App\Domain\Actions\ActionHandler;
use App\Domain\Actions\ActionOutcome;
use App\Domain\Actions\ActionRefused;
use App\Domain\Actions\Data\DemoGate;
use App\Domain\Actions\Data\RecordPlanner;
use App\Domain\Actions\PendingAction;
use App\Jobs\SeedDemoDataJob;
use App\Models\AiGenSession;
use App\Publish\DemoData\DemoDataSeeder;
use App\Publish\TenantWriter;

/**
 * 生成 / 清除演示数据。走的是工作台按钮那同一套后台任务和账本：清除只删账本里记着的演示数据，碰不到真实数据。
 */
class DemoHandler implements ActionHandler
{
    public function __construct(
        private readonly DemoGate $gate,
        private readonly DemoDataSeeder $seeder,
        private readonly RecordPlanner $planner,
    ) {}

    public function kinds(): array
    {
        return [PendingAction::DEMO_SEED, PendingAction::DEMO_CLEAR];
    }

    public function execute(PendingAction $action, AiGenSession $session, callable $progress): ActionOutcome
    {
        $this->planner->assertNotDelegated();
        $state = $this->gate->check($session);

        return $action->kind === PendingAction::DEMO_SEED ? $this->seed($action, $session, $state) : $this->clear($action, $session, $state);
    }

    /** @param array{app_id: int, id_map: array<string, mixed>, live: int} $state */
    private function seed(PendingAction $action, AiGenSession $session, array $state): ActionOutcome
    {
        if ($state['live'] > 0) {
            throw new ActionRefused("这套系统里已经有 {$state['live']} 条演示数据，没有再生成。要重新生成的话，请先清除。");
        }
        // 额度已经在 PlanGate::actionScene 里按演示数据判过；任务里还有执行层的底线（QuotaGuard）
        dispatch(new SeedDemoDataJob((int) $session->id, (int) $session->company_id, (int) $action->user_id));

        return ActionOutcome::done('已经开始生成演示数据，一般要几分钟，做完后在各张表单里就能看到。');
    }

    /** @param array{app_id: int, id_map: array<string, mixed>, live: int} $state */
    private function clear(PendingAction $action, AiGenSession $session, array $state): ActionOutcome
    {
        $lock = $this->gate->lock($session, 1800);
        if (! $lock->get()) {
            throw new ActionRefused('演示数据正在处理中，请稍后再试。');
        }
        try {
            $r = $this->seeder->clear(new TenantWriter((int) $session->company_id, (int) $action->user_id), (int) $session->company_id, (int) $session->id, $state['app_id'], $state['id_map']);
        } finally {
            $lock->release();
        }
        $done = (int) $r['instances'];
        $left = (int) $r['remaining'];
        if ($left > 0) {
            throw new ActionRefused("清除了 {$done} 条演示数据，还有 {$left} 条没有清掉（可能已经被人改过或正在审批）。请稍后再清一次，还不行就到表单里手工删除。");
        }

        return ActionOutcome::done($done > 0 ? "已清除 {$done} 条演示数据，真实数据没有动。" : '没有需要清除的演示数据。', ['deleted' => $done]);
    }
}
