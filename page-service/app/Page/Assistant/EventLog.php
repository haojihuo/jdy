<?php

namespace App\Page\Assistant;

use App\Models\AssistEvent;
use App\Models\AssistThread;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 给界面看的事件（docs/assistant-api.md §2）。
 *
 * 事件有两个号：seq 是它在这个页面对话里的位置，定了不变；rev 是「第几次变动」，新加一条、改一条都往上涨。
 * 界面轮询时带上次拿到的 cursor（= 当时的 last_rev），这里回 rev 比它大的事件——新加的和变了的都在里面，
 * 界面按 seq 覆盖。助手说的话会一段一段变长、步骤会从进行中变成完成，都是同一个 seq 再发一遍。
 */
final class EventLog
{
    /** 一次最多回多少条（只给最近的） */
    public const PAGE = 500;

    public function thread(int $pageId): AssistThread
    {
        $thread = AssistThread::query()->where('page_id', $pageId)->first();
        if ($thread !== null) {
            return $thread;
        }
        try {
            return AssistThread::query()->create(['page_id' => $pageId]);
        } catch (QueryException) {
            // 两个请求同时建：唯一索引拦住后面那个
            return AssistThread::query()->where('page_id', $pageId)->firstOrFail();
        }
    }

    /** @param  array<string, mixed>  $payload */
    public function append(int $pageId, ?int $runId, string $type, array $payload, ?string $ref = null): AssistEvent
    {
        $this->thread($pageId);

        return DB::transaction(function () use ($pageId, $runId, $type, $payload, $ref): AssistEvent {
            $thread = AssistThread::query()->where('page_id', $pageId)->lockForUpdate()->firstOrFail();
            $thread->last_seq++;
            $thread->last_rev++;
            $thread->save();

            return AssistEvent::query()->create([
                'page_id' => $pageId,
                'run_id' => $runId,
                'seq' => $thread->last_seq,
                'rev' => $thread->last_rev,
                'type' => $type,
                'ref' => $ref,
                'payload' => $payload,
            ]);
        });
    }

    /**
     * 改一条已有的事件（整个换掉内容）。
     *
     * @param  array<string, mixed>  $payload
     */
    public function update(AssistEvent $event, array $payload): void
    {
        DB::transaction(function () use ($event, $payload): void {
            $thread = AssistThread::query()->where('page_id', $event->page_id)->lockForUpdate()->firstOrFail();
            $thread->last_rev++;
            $thread->save();
            $event->payload = $payload;
            $event->rev = $thread->last_rev;
            $event->save();
        });
    }

    /**
     * 改一条事件里的几项。
     *
     * @param  array<string, mixed>  $changes
     */
    public function patch(AssistEvent $event, array $changes): void
    {
        $this->update($event, array_merge($event->payload ?? [], $changes));
    }

    public function byRef(int $pageId, string $ref): ?AssistEvent
    {
        return AssistEvent::query()->where('page_id', $pageId)->where('ref', $ref)->orderByDesc('id')->first();
    }

    /**
     * cursor 之后新加的和变了的事件，按 seq 从小到大。
     *
     * @return array{events: list<array<string, mixed>>, cursor: int}
     */
    public function since(int $pageId, int $cursor): array
    {
        $thread = AssistThread::query()->where('page_id', $pageId)->first();
        if ($thread === null) {
            return ['events' => [], 'cursor' => 0];
        }
        // 先读号再读事件：读事件的时候又有新的也不要紧，下一次带着这个号来还会拿到
        $now = (int) $thread->last_rev;
        $events = AssistEvent::query()->where('page_id', $pageId)->where('rev', '>', max(0, $cursor))->where('rev', '<=', $now)
            ->orderByDesc('seq')->limit(self::PAGE)->get()->reverse()->values();

        return ['events' => $events->map(fn (AssistEvent $e): array => self::present($e))->all(), 'cursor' => $now];
    }

    /** @return array<string, mixed> */
    public static function present(AssistEvent $event): array
    {
        return [
            'seq' => $event->seq,
            'type' => $event->type,
            'at' => $event->created_at?->copy()->timezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
            'run_id' => $event->run_id,
        ] + ($event->payload ?? []);
    }
}
