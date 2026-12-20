<?php

namespace App\Page\Assistant;

use App\Billing\PageBilling;
use App\Models\AssistEvent;
use App\Models\AssistRun;

/**
 * 结束一轮任务：做完了、失败了、被停了、后台进程没了，都从这里走。
 * 把界面上还挂着的东西收掉（没回答的问题、没确认的方案、转着圈的步骤、没说完的话），留一条说明，把页面的「在办」位置让出来。
 */
final class RunCloser
{
    public function __construct(
        private readonly EventLog $events,
        private readonly PageBilling $billing,
        private readonly AutoPublisher $autoPublisher,
    ) {}

    public function close(AssistRun $run, string $status, ?string $code = null, ?string $message = null, bool $retryable = true): void
    {
        $open = AssistEvent::query()->where('page_id', $run->page_id)->where('run_id', $run->id)
            ->whereIn('type', ['question', 'plan', 'step', 'assistant_text'])->orderByDesc('id')->limit(300)->get();
        foreach ($open as $event) {
            $p = $event->payload ?? [];
            $changes = match (true) {
                $event->type === 'question' && ($p['answered'] ?? null) === null => ['answered' => ['void' => true]],
                $event->type === 'plan' && ($p['status'] ?? '') === 'pending' => ['status' => 'void'],
                $event->type === 'step' && in_array($p['status'] ?? '', ['running', 'waiting'], true) => ['status' => 'failed', 'detail' => $status === AssistRun::STOPPED ? '已停止' : '没做完'],
                $event->type === 'assistant_text' && ($p['streaming'] ?? false) === true => ['streaming' => false],
                default => null,
            };
            if ($changes !== null) {
                $this->events->patch($event, $changes);
            }
        }

        if ($status === AssistRun::FAILED) {
            $this->events->append($run->page_id, $run->id, 'error', [
                'message' => mb_substr($message ?? '这一轮没做完。', 0, 500),
                'retryable' => $retryable,
                'code' => $code ?? 'INTERNAL',
            ]);
        } elseif ($status === AssistRun::STOPPED) {
            $this->events->append($run->page_id, $run->id, 'notice', ['level' => 'info', 'text' => $message ?? '已停止。']);
        }

        // 自动模式（按需求书生成，契约 17 · A9）：做完就把这一轮编译通过的版本发布出去；发不了记下原因
        if ($status === AssistRun::DONE && ! empty($run->state['auto_publish']) && ! array_key_exists('auto_published', (array) $run->state)) {
            $why = $this->autoPublisher->publish($run);
            $state = $run->state ?? [];
            $state['auto_published'] = $why === null;
            $state['auto_publish_error'] = $why;
            $run->state = $state;
            $this->events->append($run->page_id, $run->id, 'notice', ['level' => $why === null ? 'info' : 'warning', 'text' => $why === null ? '已按需求书自动发布。' : '没有自动发布：'.$why]);
        }

        $run->status = $status;
        $run->active_page_id = null;
        $run->activity = null;
        $run->stop_requested = false;
        $run->error_code = $status === AssistRun::FAILED ? ($code ?? 'INTERNAL') : null;
        $run->error = $status === AssistRun::FAILED ? mb_substr((string) $message, 0, 500) : null;
        $run->finished_at = now();
        // 套餐：调过模型的算一次「页面助手运行」，没调过的释放预留；槽位还掉
        $this->billing->finishAssist($run);
        $run->save();
    }
}
