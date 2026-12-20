<?php

namespace App\Page\Assistant;

use App\Billing\AiService;
use App\Llm\CallObserver;
use App\Llm\LlmException;
use App\Llm\ModelSpec;
use App\Llm\StreamSink;
use App\Models\AssistCall;
use App\Models\AssistEvent;
use App\Models\AssistThread;
use Illuminate\Support\Facades\DB;

/**
 * 一次模型请求进行中：把流里来的东西变成界面看得到的进度，顺带记账。
 *   - 正文：一条 assistant_text 事件，边收边变长（最多 0.7 秒改一次库）；
 *   - 思考、工具调用的参数：只改「现在在干什么」（思考的原文不给界面）；
 *   - 每试一次模型记一行 pg_assist_calls，成了的那次去 ai-service 记点数。
 */
final class RunSink implements CallObserver, StreamSink
{
    private const TOOL_WORDS = [
        'write_page' => '写页面代码',
        'edit_page' => '改页面代码',
        'save_manifest' => '定页面要读的数据',
        'propose_plan' => '写方案',
        'ask_user' => '准备问你',
        'done' => '写交付说明',
    ];

    private ?AssistEvent $event = null;

    private string $text = '';

    private float $lastFlush = 0.0;

    public function __construct(
        private readonly RunContext $c,
        private readonly AiService $ai,
    ) {}

    // ---- StreamSink ----

    public function content(string $delta): void
    {
        $this->text .= $delta;
        $this->c->activity('writing', '正在回复');
        $now = microtime(true);
        if ($this->event === null && trim($this->text) !== '') {
            $ref = $this->c->ref('t');
            $this->event = $this->c->emit('assistant_text', ['id' => $ref, 'text' => $this->text, 'streaming' => true], $ref);
            $this->lastFlush = $now;
        } elseif ($this->event !== null && $now - $this->lastFlush >= 0.7) {
            $this->c->events->patch($this->event, ['text' => $this->text]);
            $this->lastFlush = $now;
        }
    }

    public function reasoning(string $delta): void
    {
        $this->c->activity('thinking', '思考中');
    }

    public function toolCall(int $index, string $name, int $argumentChars): void
    {
        $word = self::TOOL_WORDS[$name] ?? '';
        if ($word === '') {
            return;
        }
        // 每多 500 字换一次说法，界面上看得出在动
        $shown = intdiv($argumentChars, 500) * 500;
        $this->c->activity('writing', $shown > 0 ? "正在{$word}（已写 ".number_format($shown).' 字）' : "正在{$word}");
    }

    public function alive(): bool
    {
        $this->c->beat();

        return ! $this->c->stopRequested();
    }

    public function discard(): void
    {
        $this->text = '';
        if ($this->event !== null) {
            $this->c->events->patch($this->event, ['text' => '', 'streaming' => true]);
        }
    }

    /** 这一次请求收完了：把说的话定下来。回说了什么 */
    public function finish(): string
    {
        if ($this->event !== null) {
            $this->c->events->patch($this->event, ['text' => $this->text, 'streaming' => false]);
        }
        $text = $this->text;
        $this->event = null;
        $this->text = '';

        return $text;
    }

    // ---- CallObserver ----

    public function attempt(array $row): void
    {
        $run = $this->c->run;
        $ok = ($row['status'] ?? '') === 'ok';
        $points = null;
        if ($ok) {
            $points = $this->ai->report($run->company_id, $run->user_id, $run->page_id, (string) $row['model'], [
                'prompt_tokens' => (int) ($row['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($row['completion_tokens'] ?? 0),
                'cached_tokens' => (int) ($row['cached_tokens'] ?? 0),
            ], \App\Billing\PageBilling::runDelegate($run));
        }
        AssistCall::query()->create([
            'page_id' => $run->page_id,
            'run_id' => $run->id,
            'user_id' => $run->user_id,
            'provider' => (string) $row['provider'],
            'model' => (string) $row['model'],
            'round' => $run->rounds,
            'attempt' => (int) $row['attempt'],
            'fallback' => (bool) $row['fallback'],
            'status' => $ok ? 'ok' : 'error',
            'error_kind' => $row['error_kind'] ?? null,
            'error_code' => isset($row['error_code']) ? mb_substr((string) $row['error_code'], 0, 64) : null,
            'http_status' => $row['http_status'] ?? null,
            'error' => isset($row['error']) ? mb_substr((string) $row['error'], 0, 300) : null,
            'prompt_tokens' => (int) ($row['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($row['completion_tokens'] ?? 0),
            'reasoning_tokens' => (int) ($row['reasoning_tokens'] ?? 0),
            'cached_tokens' => (int) ($row['cached_tokens'] ?? 0),
            'first_chunk_ms' => $row['first_chunk_ms'] ?? null,
            'duration_ms' => (int) ($row['duration_ms'] ?? 0),
            'finish_reason' => isset($row['finish_reason']) ? mb_substr((string) $row['finish_reason'], 0, 16) : null,
            'points' => $points,
            'billed_at' => $points !== null ? now() : null,
            'created_at' => now(),
        ]);

        $in = (int) ($row['prompt_tokens'] ?? 0);
        $out = (int) ($row['completion_tokens'] ?? 0);
        $run->calls++;
        $run->input_tokens += $in;
        $run->output_tokens += $out;
        $run->points += (float) ($points ?? 0);
        $run->save();
        AssistThread::query()->where('page_id', $run->page_id)->update([
            'calls' => DB::raw('calls + 1'),
            'input_tokens' => DB::raw('input_tokens + '.$in),
            'output_tokens' => DB::raw('output_tokens + '.$out),
            'points' => DB::raw('points + '.sprintf('%.3F', (float) ($points ?? 0))),
        ]);
    }

    public function switched(ModelSpec $from, ModelSpec $to, LlmException $why): void
    {
        $reason = match ($why->kind) {
            LlmException::REFUSED => '账户或密钥不让用',
            LlmException::RATE_LIMIT => '一直被限流',
            default => '连着几次没回应',
        };
        $this->c->notice("{$from->providerLabel}（{$from->id}）{$reason}，这一轮改用备用的{$to->providerLabel}（{$to->id}）接着做。", 'warning');
    }

    public function waiting(ModelSpec $spec, int $seconds, LlmException $why): void
    {
        $this->c->activity('thinking', $why->kind === LlmException::RATE_LIMIT ? "模型那边在限流，{$seconds} 秒后再试" : "模型没回应，{$seconds} 秒后再试");
    }
}
