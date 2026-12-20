<?php

namespace App\Pm;

use App\Models\HsEvent;
use App\Models\HsMessage;
use App\Models\HsPmSession;

/**
 * 工作台可见性的唯一出口：事件（轮询流）+ 对话流消息。
 * 研究 / 提问 / 计划每一步都经这里落库，前端 `GET pm/events?after=` 拉增量。
 */
final class Emitter
{
    /** @param array<string, mixed> $payload */
    public function emit(HsPmSession $s, string $type, array $payload = []): void
    {
        HsEvent::query()->create(['session_id' => $s->id, 'type' => $type, 'payload' => $payload]);
    }

    public function status(HsPmSession $s, string $status, ?string $note = null): void
    {
        $s->status = $status;
        $s->save();
        $this->emit($s, 'status', ['status' => $status, 'note' => $note]);
    }

    public function stats(HsPmSession $s): void
    {
        $this->emit($s, 'stats', $s->statsArray());
    }

    public function log(HsPmSession $s, string $text, string $level = 'info'): void
    {
        $this->emit($s, 'log', ['level' => $level, 'text' => mb_substr($text, 0, 2000)]);
    }

    /** @param array<string, mixed> $meta */
    public function message(HsPmSession $s, string $role, string $kind, ?string $content, array $meta = []): HsMessage
    {
        $m = HsMessage::query()->create(['session_id' => $s->id, 'role' => $role, 'kind' => $kind, 'content' => $content, 'meta' => $meta]);
        $this->emit($s, 'message', ['id' => $m->id, 'role' => $role, 'kind' => $kind, 'content' => $content, 'meta' => $meta, 'created_at' => $m->created_at?->toIso8601String()]);

        return $m;
    }

    /** 阶段卡片（「需求完整度 62% → 78%」「研究报告 v1」「计划书 v2」） */
    public function card(HsPmSession $s, string $kind, string $title, array $meta = []): HsMessage
    {
        return $this->message($s, 'card', $kind, $title, $meta);
    }

    public function fail(HsPmSession $s, string $error): void
    {
        $s->last_error = mb_substr($error, 0, 500);
        $s->finished_at = now();
        $this->status($s, 'failed', $s->last_error);
        $this->message($s, 'assistant', 'error', $s->last_error);
    }
}
