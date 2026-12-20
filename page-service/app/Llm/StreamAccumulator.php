<?php

namespace App\Llm;

/**
 * 把流里的一块块数据拼成一条完整的 assistant 消息（探查文档 §8.1）。
 *   - 按行读，只要 data: 开头的行；data: [DONE] 是结束标志，没收到就算断了（哪怕连接正常关闭）。
 *   - 每块取 choices[0].delta：content 拼起来；reasoning_content 拼起来；tool_calls 按 index 合并
 *     （号和函数名只在这个 index 的第一片里，function.arguments 是一段段的字符串）；别的字符串字段照样拼起来、原样带回。
 *   - usage 在最后一块：顶层的 usage，没有就看 choices[0].usage。
 *   - 智谱每一块都带 role，不当成新消息的开头。
 */
final class StreamAccumulator
{
    private string $buffer = '';

    private string $content = '';

    private string $reasoning = '';

    private bool $sawReasoning = false;

    /** @var array<int, array{id: string, type: string, name: string, arguments: string}> */
    private array $calls = [];

    /** @var array<string, string> */
    private array $extra = [];

    private bool $done = false;

    private string $finish = '';

    /** @var array<string, mixed> */
    private array $usage = [];

    private int $chunks = 0;

    public function __construct(private readonly ?StreamSink $sink = null) {}

    public function feed(string $bytes): void
    {
        $this->buffer .= $bytes;
        while (($at = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $at), "\r");
            $this->buffer = substr($this->buffer, $at + 1);
            $this->line($line);
        }
    }

    /** 连接关了以后把最后一行（没有换行结尾的）也处理掉 */
    public function end(): void
    {
        if ($this->buffer !== '') {
            $line = rtrim($this->buffer, "\r");
            $this->buffer = '';
            $this->line($line);
        }
    }

    public function done(): bool
    {
        return $this->done;
    }

    public function chunks(): int
    {
        return $this->chunks;
    }

    public function finishReason(): string
    {
        return $this->finish;
    }

    public function isEmpty(): bool
    {
        return $this->content === '' && $this->calls === [];
    }

    /** @return array{prompt_tokens: int, completion_tokens: int, reasoning_tokens: int, cached_tokens: int} */
    public function usage(): array
    {
        $u = $this->usage;
        $details = is_array($u['completion_tokens_details'] ?? null) ? $u['completion_tokens_details'] : [];
        $prompt = is_array($u['prompt_tokens_details'] ?? null) ? $u['prompt_tokens_details'] : [];

        return [
            'prompt_tokens' => (int) ($u['prompt_tokens'] ?? 0),
            // 已经含思考，reasoning_tokens 是其中的一部分
            'completion_tokens' => (int) ($u['completion_tokens'] ?? 0),
            'reasoning_tokens' => (int) ($details['reasoning_tokens'] ?? 0),
            'cached_tokens' => (int) ($prompt['cached_tokens'] ?? $u['cached_tokens'] ?? $u['prompt_cache_hit_tokens'] ?? 0),
        ];
    }

    /**
     * 整条 assistant 消息，就是下一次请求要带回去的样子。
     *
     * @return array<string, mixed>
     */
    public function message(): array
    {
        $calls = [];
        ksort($this->calls);
        foreach ($this->calls as $c) {
            $calls[] = [
                'id' => $c['id'],
                'type' => $c['type'] !== '' ? $c['type'] : 'function',
                'function' => ['name' => $c['name'], 'arguments' => $c['arguments'] !== '' ? $c['arguments'] : '{}'],
            ];
        }
        $message = ['role' => 'assistant', 'content' => $this->content !== '' ? $this->content : ($calls !== [] ? null : '')];
        if ($this->sawReasoning) {
            $message['reasoning_content'] = $this->reasoning;
        }
        foreach ($this->extra as $key => $value) {
            $message[$key] = $value;
        }
        if ($calls !== []) {
            $message['tool_calls'] = $calls;
        }

        return $message;
    }

    private function line(string $line): void
    {
        if (! str_starts_with($line, 'data:')) {
            return;
        }
        $data = trim(substr($line, 5));
        if ($data === '') {
            return;
        }
        if ($data === '[DONE]') {
            $this->done = true;

            return;
        }
        $json = json_decode($data, true);
        if (! is_array($json)) {
            return;
        }
        $this->chunks++;
        if (is_array($json['usage'] ?? null)) {
            $this->usage = $json['usage'];
        }
        $choice = $json['choices'][0] ?? null;
        if (! is_array($choice)) {
            return;
        }
        if (is_array($choice['usage'] ?? null) && $this->usage === []) {
            $this->usage = $choice['usage'];
        }
        if (is_string($choice['finish_reason'] ?? null) && $choice['finish_reason'] !== '') {
            $this->finish = $choice['finish_reason'];
        }
        $delta = $choice['delta'] ?? null;
        if (! is_array($delta)) {
            return;
        }
        foreach ($delta as $key => $value) {
            if ($key === 'role' || $value === null) {
                continue;
            }
            if ($key === 'content') {
                $text = is_array($value) ? implode('', array_map(fn ($b) => is_array($b) ? (string) ($b['text'] ?? '') : '', $value)) : (is_string($value) ? $value : '');
                if ($text !== '') {
                    $this->content .= $text;
                    $this->sink?->content($text);
                }
            } elseif ($key === 'reasoning_content') {
                $this->sawReasoning = true;
                if (is_string($value) && $value !== '') {
                    $this->reasoning .= $value;
                    $this->sink?->reasoning($value);
                }
            } elseif ($key === 'tool_calls') {
                if (is_array($value)) {
                    $this->mergeCalls($value);
                }
            } elseif (is_string($value) && $value !== '') {
                // 各家将来加的新字段：拼起来、原样带回
                $this->extra[$key] = ($this->extra[$key] ?? '').$value;
            }
        }
    }

    /** @param  array<int, mixed>  $fragments */
    private function mergeCalls(array $fragments): void
    {
        foreach (array_values($fragments) as $position => $f) {
            if (! is_array($f)) {
                continue;
            }
            $index = isset($f['index']) && is_numeric($f['index']) ? (int) $f['index'] : $position;
            $this->calls[$index] ??= ['id' => '', 'type' => '', 'name' => '', 'arguments' => ''];
            $call = &$this->calls[$index];
            if (is_string($f['id'] ?? null) && $f['id'] !== '' && $call['id'] === '') {
                $call['id'] = $f['id'];
            }
            if (is_string($f['type'] ?? null) && $f['type'] !== '' && $call['type'] === '') {
                $call['type'] = $f['type'];
            }
            $fn = is_array($f['function'] ?? null) ? $f['function'] : [];
            if (is_string($fn['name'] ?? null) && $fn['name'] !== '' && $call['name'] === '') {
                $call['name'] = $fn['name'];
            }
            if (is_string($fn['arguments'] ?? null) && $fn['arguments'] !== '') {
                $call['arguments'] .= $fn['arguments'];
            }
            $this->sink?->toolCall($index, $call['name'], mb_strlen($call['arguments']));
            unset($call);
        }
    }
}
