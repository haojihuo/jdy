<?php

namespace App\Billing;

/**
 * 执行层的额度检查：真正调模型之前再判一次（审计 Z-045）。
 *
 * PlanGate 中间件靠一张路由清单判额，清单漏一条就多一个不限量的入口（批量小工具、工具草稿都漏过）。
 * 这里挂在模型客户端的调用入口（DeepSeekClient::beforeCall），不管从哪条路由、哪个队列任务进来，
 * 只要是替某个企业调模型，就必须过这一关 —— 中间件降级为「预检」（提前给出友好提示 + 起步余额 + 预占）。
 *
 * 「进行中不中断」的原则不变：同一次请求 / 同一个队列任务里只在第一次模型调用时判，
 * 放行后本次动作内不再判（UsageContext 上记着 admitted，换企业或任务结束时清掉）。
 * 没有企业上下文的调用（命令行、内置专家维护）不判，和记账口径一致。
 *
 * 接 billing 以后多一条：单次 AI 任务上限（ai_run_max_points，CAP）。这次请求 / 队列任务累计花的点到了套餐的单次上限，
 * 下一次模型调用前就拒（402 QUOTA_EXCEEDED，meter = ai_run_max_points）。这一条每次调用都判，不受「已放行」影响——
 * 它管的正是「一次任务别无限地跑下去」。
 *
 * 按「一轮」预占的动作（问数，RT4-2）也每次调用都判：这一轮占着的点数不够下一次调用就补占，补不到就拒，
 * 这样并发的几轮加起来不会超过余额。
 */
final class QuotaGuard
{
    public function __construct(
        private readonly QuotaService $quota,
        private readonly UsageContext $context,
        private readonly AiBilling $billing,
    ) {}

    /** @throws QuotaException */
    public function beforeModelCall(): void
    {
        if (! $this->context->hasCompany() || ! $this->quota->enforced()) {
            return;
        }
        if ($this->billing->enabled() && $this->context->spent() > 0) {
            $this->billing->assertRunCap($this->context->companyId(), $this->context->spent());
        }
        // 按「一轮」预占的动作（RT4-2）：这一轮剩下的不够下一次调用就补占，补不到就停在这里，不透支
        $round = $this->context->round();
        if ($round !== null && $round->left() < $round->nextCallNeed()) {
            $this->quota->topUp($round, $round->nextCallNeed() - max(0.0, $round->left()));
        }
        if ($this->context->admitted()) {
            return;
        }

        // 只看「账本已用 < 上限」，不算预占：否则动作会被自己在门禁处记的那笔预占卡住
        $this->quota->assertAvailable($this->context->companyId());
        $this->context->admit();
    }
}
