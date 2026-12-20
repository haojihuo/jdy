<?php

namespace App\Page\Assistant;

use App\Models\AssistEvent;
use App\Models\AssistMessage;
use App\Models\AssistRun;
use App\Models\Page;

/**
 * 一轮任务干活时手边的东西：任务、页面、事件、助手手上的草稿（存在任务的 state 里）、计时、报平安。
 *
 * state 里放的：
 *   manifest / source     清单草稿、源码草稿（开工时从页面当前版本带过来）
 *   base_from             开工时页面当前版本读了哪些表（"form:4:185"、"flow:25"），读新的表要先有确认过的方案
 *   plan_accepted         这一轮里用户确认过方案
 *   dirty                 草稿改过、还没编译通过
 *   changed               这一轮里草稿改过
 *   built_version_id      草稿最后一次编译通过存成了哪一版
 *   rewrites              这一轮整体重写了几次源码
 *   shot_seen             最后一次截图是哪一版的
 *   nudged                连着几回只说话不调工具
 *   n                     各种事件的流水号 {t, s, q, p}
 *   calls                 这一轮模型要调的工具，逐个记结果：[{id, name, result|null, wait: ask|plan|null, ref, step}]
 *   call_total            这一轮模型一共要调几个工具（进程中断以后知道哪些没执行）
 *   after                 工具结果后面要跟着发给模型的消息（截图）
 */
final class RunContext
{
    private float $sliceStart;

    private float $lastBeat = 0.0;

    private float $lastStopCheck = 0.0;

    private bool $stop = false;

    public function __construct(
        public readonly AssistRun $run,
        public readonly Page $page,
        public readonly EventLog $events,
    ) {
        $this->sliceStart = microtime(true);
    }

    // ---- state ----

    public function get(string $key, mixed $default = null): mixed
    {
        return ($this->run->state ?? [])[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $state = $this->run->state ?? [];
        $state[$key] = $value;
        $this->run->state = $state;
    }

    public function save(): void
    {
        $this->run->save();
    }

    /** 下一个事件号：t-12-1、s-12-3…… */
    public function ref(string $prefix): string
    {
        $n = (array) $this->get('n', []);
        $n[$prefix] = (int) ($n[$prefix] ?? 0) + 1;
        $this->put('n', $n);

        return "{$prefix}-{$this->run->id}-{$n[$prefix]}";
    }

    // ---- 事件 ----

    /** @param  array<string, mixed>  $payload */
    public function emit(string $type, array $payload, ?string $ref = null): AssistEvent
    {
        return $this->events->append($this->page->id, $this->run->id, $type, $payload, $ref);
    }

    public function notice(string $text, string $level = 'info'): void
    {
        $this->emit('notice', ['level' => $level, 'text' => $text]);
    }

    // ---- 发给模型的对话 ----

    /** @param  array<string, mixed>  $message */
    public function remember(array $message, ?string $model = null): void
    {
        $seq = (int) AssistMessage::query()->where('run_id', $this->run->id)->max('seq') + 1;
        AssistMessage::query()->create([
            'run_id' => $this->run->id,
            'seq' => $seq,
            'role' => (string) ($message['role'] ?? ''),
            'payload' => $message,
            'model' => $model,
            'created_at' => now(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function messages(): array
    {
        return AssistMessage::query()->where('run_id', $this->run->id)->orderBy('seq')->get()
            ->map(fn (AssistMessage $m): array => $m->payload)->all();
    }

    // ---- 现在在干什么、计时、报平安 ----

    public function activity(string $kind, string $label): void
    {
        $now = $this->run->activity;
        if (is_array($now) && ($now['kind'] ?? '') === $kind && ($now['label'] ?? '') === $label) {
            return;
        }
        $this->run->activity = ['kind' => $kind, 'label' => $label, 'since' => now()->toIso8601String()];
        $this->beat(true);
    }

    /** 把这一段干活的时间记到任务上（等人回答的时间不算） */
    public function clock(): void
    {
        $now = microtime(true);
        $this->run->work_ms += (int) round(($now - $this->sliceStart) * 1000);
        $this->sliceStart = $now;
    }

    /** 报平安：告诉别的后台进程「这一轮有人在做」。平时 5 秒一次 */
    public function beat(bool $force = false): void
    {
        $now = microtime(true);
        if (! $force && $now - $this->lastBeat < 5.0) {
            return;
        }
        $this->lastBeat = $now;
        $this->clock();
        $this->run->heartbeat_at = now();
        $this->run->save();
    }

    /** 用户点了停止没有（2 秒看一次库） */
    public function stopRequested(bool $force = false): bool
    {
        if ($this->stop) {
            return true;
        }
        $now = microtime(true);
        if (! $force && $now - $this->lastStopCheck < 2.0) {
            return false;
        }
        $this->lastStopCheck = $now;
        $this->stop = (bool) AssistRun::query()->whereKey($this->run->id)->value('stop_requested');

        return $this->stop;
    }
}
