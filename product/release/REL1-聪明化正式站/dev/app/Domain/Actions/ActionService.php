<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Handlers\DemoHandler;
use App\Domain\Actions\Handlers\MemoryHandler;
use App\Domain\Actions\Handlers\RecordHandler;
use App\Domain\Actions\Handlers\RuleHandler;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * 待确认操作的一生（契约 30 · 2.5）：提出 → 人点确认 / 取消 / 过期 → 执行一次 → 结果。
 *
 * confirm() 是唯一会执行的地方，只有 HTTP 的确认接口调它；AI 回合里调用会直接报错（AiFlowGuard）。
 * 「只执行一次」靠一条带条件的 UPDATE：status=pending 且没过期且是本人，更新到 1 行的那个请求才往下走。
 */
class ActionService
{
    public const TTL_MINUTES = 30;

    /** 执行中超过这么久没动静，按中断处理（确认请求最长也就几分钟；清演示数据给到半小时） */
    private const STALE_MINUTES = 35;

    private const HANDLERS = [RuleHandler::class, MemoryHandler::class, DemoHandler::class, RecordHandler::class];

    public function __construct(private readonly ActionAccess $access) {}

    /** 落一张确认卡。只写这张表，不碰任何业务数据 */
    public function propose(AiGenSession $session, int $userId, ActionDraft $draft): PendingAction
    {
        if ($userId <= 0) {
            throw new ActionRefused('没有认出是谁在操作，请重新登录后再试。');
        }
        $this->handlerFor($draft->kind);

        // 一模一样的操作又提了一遍：旧卡作废，免得两张都点了执行两次
        PendingAction::query()
            ->where('session_id', $session->id)->where('user_id', $userId)
            ->where('status', PendingAction::PENDING)->where('kind', $draft->kind)
            ->get()
            ->filter(static fn (PendingAction $a): bool => $a->payload_json == $draft->payload)
            ->each(fn (PendingAction $a) => $this->close($a, PendingAction::REJECTED, '同样的操作重新提了一次，以新的那张为准。'));

        return PendingAction::query()->create([
            'company_id' => (int) $session->company_id,
            'session_id' => (int) $session->id,
            'user_id' => $userId,
            'kind' => $draft->kind,
            'title' => mb_substr($draft->title, 0, 200),
            'summary' => mb_substr($draft->summary, 0, 1000),
            'risk' => $draft->risk,
            'payload_json' => $draft->payload,
            'preview_json' => ['columns' => $draft->columns, 'rows' => $draft->rows, 'total' => $draft->total, 'notes' => $draft->notes],
            'status' => PendingAction::PENDING,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);
    }

    /**
     * 卡片里有业务数据的内容，只给提出的人看；别人看不到这张卡。
     *
     * @return list<PendingAction>
     */
    public function list(AiGenSession $session, int $userId, ?string $status): array
    {
        $this->sweep($session);

        return PendingAction::query()
            ->where('company_id', $session->company_id)->where('session_id', $session->id)->where('user_id', $userId)
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->limit(100)->get()->reverse()->values()->all();
    }

    public function find(AiGenSession $session, int $userId, int $id): ?PendingAction
    {
        $this->sweep($session);

        return PendingAction::query()
            ->where('company_id', $session->company_id)->where('session_id', $session->id)->where('user_id', $userId)
            ->whereKey($id)->first();
    }

    /** 这个人在这个会话里最近一张还能确认的卡 */
    public function latestPending(AiGenSession $session, int $userId): ?PendingAction
    {
        return PendingAction::query()
            ->where('session_id', $session->id)->where('user_id', $userId)
            ->where('status', PendingAction::PENDING)->where('expires_at', '>', now())
            ->orderByDesc('id')->first();
    }

    /**
     * 人点了「确认执行」。重复点、两个页签同时点：只有抢到的那次执行，其余拿到当前状态。
     *
     * @throws ActionRefused 已取消 / 已过期 / 没有权限
     */
    public function confirm(AiGenSession $session, PendingAction $action, int $userId): PendingAction
    {
        AiFlowGuard::assertHumanTriggered('执行待确认的操作');
        if ((int) $action->session_id !== (int) $session->id || (int) $action->company_id !== (int) $session->company_id || (int) $action->user_id !== $userId) {
            throw new ActionRefused('只有提出这个操作的人才能确认。');
        }
        $handler = $this->handlerFor($action->kind);

        $claimed = PendingAction::query()
            ->whereKey($action->id)
            ->where('company_id', $session->company_id)->where('session_id', $session->id)->where('user_id', $userId)
            ->where('status', PendingAction::PENDING)
            ->where('expires_at', '>', now())
            ->update(['status' => PendingAction::EXECUTING, 'executed_at' => now(), 'updated_at' => now()]);

        $action->refresh();
        if ($claimed !== 1) {
            if ($action->status === PendingAction::PENDING) {
                $this->close($action, PendingAction::EXPIRED, '这张确认卡已经过期。');
                $action->refresh();
            }
            if ($action->status === PendingAction::EXPIRED) {
                throw new ActionRefused('这张确认卡超过 '.self::TTL_MINUTES.' 分钟已经过期，没有执行。请把要求再说一遍，我重新列给你确认。');
            }
            if ($action->status === PendingAction::REJECTED) {
                throw new ActionRefused('这个操作已经取消，没有执行。还需要的话请把要求再说一遍。');
            }

            return $action; // 正在执行 / 已有结果：如实返回，不再做一次
        }

        @ignore_user_abort(true);
        @set_time_limit(0);

        try {
            if (! $this->access->canEdit((int) $session->company_id, $userId)) {
                throw new ActionRefused('你现在没有 AI 工作台的编辑权限，没有执行。请联系企业管理员开通后再试。');
            }
            $outcome = $handler->execute($action, $session, function (array $result) use ($action): void {
                PendingAction::query()->whereKey($action->id)->update(['result_json' => json_encode($result, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            });
            $status = $outcome->ok() ? PendingAction::DONE : PendingAction::FAILED;
            $result = $outcome->toArray(self::verb($action->kind));
        } catch (ActionRefused $e) {
            [$status, $result] = [PendingAction::FAILED, ['message' => $e->getMessage()] + $this->partial($action)];
        } catch (Throwable $e) {
            Log::error('ai.action.failed', ['action_id' => $action->id, 'kind' => $action->kind, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $partial = $this->partial($action);
            $done = (int) ($partial['success'] ?? 0);
            [$status, $result] = [PendingAction::FAILED, [
                'message' => $done > 0
                    ? "执行到一半出错了：已经做完 {$done} 条，后面的没有确认结果。请先到表单里核对，再决定要不要重新提。"
                    : '执行时出错了。请先核对一下有没有生效，没有的话稍后把要求再说一遍。',
            ] + $partial];
        }

        PendingAction::query()->whereKey($action->id)->where('status', PendingAction::EXECUTING)
            ->update(['status' => $status, 'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

        Log::info('ai.action.executed', ['action_id' => $action->id, 'kind' => $action->kind, 'company_id' => $action->company_id, 'user_id' => $userId, 'status' => $status]);

        return $action->refresh();
    }

    /** 取消。已经执行过 / 正在执行的不受影响，返回当前状态 */
    public function reject(AiGenSession $session, PendingAction $action, int $userId): PendingAction
    {
        if ((int) $action->session_id !== (int) $session->id || (int) $action->user_id !== $userId) {
            throw new ActionRefused('只有提出这个操作的人才能取消。');
        }
        $this->close($action, PendingAction::REJECTED, '已取消，没有执行。');

        return $action->refresh();
    }

    // ---------- 内部 ----------

    private function close(PendingAction $action, string $status, string $message): void
    {
        PendingAction::query()->whereKey($action->id)->where('status', PendingAction::PENDING)
            ->update(['status' => $status, 'result_json' => json_encode(['message' => $message], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
    }

    /** 读的时候顺手把过期的、执行中断的收掉，界面上不会一直转圈 */
    private function sweep(AiGenSession $session): void
    {
        PendingAction::query()->where('session_id', $session->id)->where('status', PendingAction::PENDING)->where('expires_at', '<=', now())
            ->update(['status' => PendingAction::EXPIRED, 'result_json' => json_encode(['message' => '超过 '.self::TTL_MINUTES.' 分钟没有确认，已作废，没有执行。'], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

        PendingAction::query()->where('session_id', $session->id)->where('status', PendingAction::EXECUTING)->where('updated_at', '<=', now()->subMinutes(self::STALE_MINUTES))
            ->get()
            ->each(function (PendingAction $a): void {
                $partial = $this->partial($a);
                $done = (int) ($partial['success'] ?? 0);
                PendingAction::query()->whereKey($a->id)->where('status', PendingAction::EXECUTING)->update([
                    'status' => PendingAction::FAILED,
                    'result_json' => json_encode(['message' => '执行中断了'.($done > 0 ? "，已经做完 {$done} 条" : '').'。请先到系统里核对实际情况，再决定要不要重新提。'] + $partial, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
            });
    }

    /** @return array<string, mixed> 执行过程中已经记下的逐条结果 */
    private function partial(PendingAction $action): array
    {
        $saved = PendingAction::query()->whereKey($action->id)->first()?->result_json;

        return is_array($saved) ? array_intersect_key($saved, ['success' => 1, 'failed' => 1, 'items' => 1]) : [];
    }

    private function handlerFor(string $kind): ActionHandler
    {
        foreach (self::HANDLERS as $class) {
            $handler = app($class);
            if (in_array($kind, $handler->kinds(), true)) {
                return $handler;
            }
        }

        throw new LogicException('没有能处理「'.$kind.'」的执行器。');
    }

    private static function verb(string $kind): string
    {
        return match ($kind) {
            PendingAction::RECORD_CREATE => '新增',
            PendingAction::RECORD_UPDATE => '修改',
            PendingAction::RECORD_DELETE => '删除',
            default => '处理',
        };
    }
}
