<?php

namespace App\Domain\Actions;

use App\Domain\Generation\Turn\TurnContext;
use LogicException;

/**
 * 「AI 自己不能发布、不能同步、不能写数据」的程序约束（契约 30 · 2.7）。
 *
 * 判据是进程里有没有正在写的 AI 回合（TurnContext）：对话、澄清、目录、流水线都在回合里跑；
 * 发布、同步、演示数据、点「确认执行」都是人点按钮发起的请求或任务，跑的时候没有回合。
 * 所以在写数据的客户端（TenantWriter、AiRunClient 的领取、Data\FormsClient 的写入）和 ActionService::confirm 里各查一次，
 * 以后有人不小心在生成流程里调到它们，会直接报错而不是悄悄写进去。规则、提示词、记忆写什么都改不了这一点。
 */
final class AiFlowGuard
{
    public static function assertHumanTriggered(string $what): void
    {
        if (TurnContext::current() !== null) {
            throw new LogicException('AI 对话过程中不能'.$what.'，需要人来点按钮。');
        }
    }
}
