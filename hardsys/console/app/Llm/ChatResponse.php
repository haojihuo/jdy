<?php

namespace App\Llm;

final class ChatResponse
{
    /**
     * @param  list<array<string, mixed>>  $toolCalls
     * @param  array{prompt_tokens:int,completion_tokens:int,reasoning_tokens:int,cached_tokens:int}  $usage
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly string $content,
        public readonly ?string $reasoning,
        public readonly array $toolCalls,
        public readonly string $finishReason,
        public readonly array $usage,
        public readonly int $durationMs,
        public readonly int $attempts,
    ) {}

    public function toAssistantMessage(): ChatMessage
    {
        return ChatMessage::assistant($this->content, $this->reasoning, $this->toolCalls ?: null);
    }

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }

    /** 尽力把正文解析成 JSON（容忍 ```json 围栏）。 */
    public function json(): ?array
    {
        $text = trim($this->content);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function totalTokens(): int
    {
        return $this->usage['prompt_tokens'] + $this->usage['completion_tokens'];
    }
}
