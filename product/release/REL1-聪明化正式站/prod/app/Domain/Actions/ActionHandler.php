<?php

namespace App\Domain\Actions;

use App\Models\AiGenSession;

/**
 * 一类待确认操作的执行器。只由 ActionService::confirm 在抢到执行权之后调用。
 *
 * 必须自己重新核对：操作人现在还有没有权限、对象还是不是预览时的样子。不满足就抛 ActionRefused，什么都不写。
 */
interface ActionHandler
{
    /** @return list<string> 负责的 kind */
    public function kinds(): array;

    /** @param  callable(array<string, mixed>): void  $progress  多条时每做完一条报一次，进程中断也能知道做到哪 */
    public function execute(PendingAction $action, AiGenSession $session, callable $progress): ActionOutcome;
}
