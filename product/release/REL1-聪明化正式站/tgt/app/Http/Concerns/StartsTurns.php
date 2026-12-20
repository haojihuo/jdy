<?php

namespace App\Http\Concerns;

use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 「开一个回合、丢给队列、立刻 202」的公共动作。
 *
 * 工作台（studio）的澄清 / 目录 / 对话都这么跑：HTTP 只负责按一下开始，模型调用在
 * worker 里，浏览器去订阅 /events/stream 看过程。老向导（wizard）与带 sync=1 的请求
 * 仍同步执行，行为不变 —— 给老前端留一个版本的过渡期。
 */
trait StartsTurns
{
    /** 这次请求该不该走后台回合 */
    protected function wantsTurn(Request $request, AiGenSession $session): bool
    {
        return $session->isStudio() && ! $request->boolean('sync');
    }

    /**
     * 开回合并派任务。后台已有活着的回合时不再开第二个，只把它回出去（幂等）。
     *
     * @param  callable(AiGenSession, string): void  $dispatch  (session, turnId) → 派任务
     * @return array{turn: array<string, mixed>|null, started: bool}
     */
    protected function startTurn(AiGenSession $session, string $kind, string $label, callable $dispatch): array
    {
        /*
         * 「有没有回合在跑 → 开回合」放在会话行锁里（审计 Z-120，与 PipelineService::start 同理）：
         * 否则两个并发请求都看到「没在跑」，各开一个回合、各派一个任务。任务在事务提交之后再派。
         */
        $turnId = DB::transaction(function () use ($session, $kind, $label): ?string {
            $locked = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }
            TurnStream::healStale($locked);
            $locked->refresh();

            if (TurnStream::isRunning($locked)) {
                return null;
            }

            return TurnStream::begin($locked, $kind, ['label' => $label])->id;
        });
        $session->refresh();

        if ($turnId === null) {
            return ['turn' => TurnStream::present($session), 'started' => false];
        }

        $dispatch($session, $turnId);

        return ['turn' => TurnStream::present($session->refresh()), 'started' => true];
    }
}
