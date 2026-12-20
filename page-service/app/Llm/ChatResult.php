<?php

namespace App\Llm;

/** 一次模型请求的结果。message 是整条 assistant 消息，原样存、原样带回。 */
final class ChatResult
{
    /**
     * @param  array<string, mixed>  $message  ['role' => 'assistant', 'content' => ..., 'reasoning_content' => ..., 'tool_calls' => [...]]
     * @param  array{prompt_tokens: int, completion_tokens: int, reasoning_tokens: int, cached_tokens: int}  $usage  completion_tokens 已经含思考
     */
    public function __construct(
        public readonly array $message,
        public readonly string $finishReason,
        public readonly array $usage,
        public readonly int $durationMs = 0,
        public readonly ?int $firstChunkMs = null,
        public string $provider = '',
        public string $model = '',
    ) {}

    /** @return list<array{id: string, name: string, arguments: string}> */
    public function toolCalls(): array
    {
        $out = [];
        foreach ((array) ($this->message['tool_calls'] ?? []) as $call) {
            if (! is_array($call)) {
                continue;
            }
            $out[] = [
                'id' => (string) ($call['id'] ?? ''),
                'name' => (string) ($call['function']['name'] ?? ''),
                'arguments' => (string) ($call['function']['arguments'] ?? '{}'),
            ];
        }

        return $out;
    }

    public function text(): string
    {
        return is_string($this->message['content'] ?? null) ? $this->message['content'] : '';
    }
}
