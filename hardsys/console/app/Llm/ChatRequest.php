<?php

namespace App\Llm;

/**
 * 一次对话请求（与厂商无关）。thinking / effort 为 null 表示用阶段默认或模型默认。
 */
final class ChatRequest
{
    /**
     * @param  list<ChatMessage>  $messages
     * @param  list<array<string, mixed>>|null  $tools  OpenAI function tools
     */
    public function __construct(
        public readonly array $messages,
        public readonly ?int $maxTokens = null,
        public readonly ?float $temperature = null,
        public readonly ?bool $thinking = null,
        public readonly ?string $effort = null,
        public readonly bool $jsonMode = false,
        public readonly ?array $tools = null,
        public readonly string|array|null $toolChoice = null,
    ) {}

    /** @param list<ChatMessage> $messages */
    public static function of(array $messages): self
    {
        return new self($messages);
    }

    public static function prompt(string $user, ?string $system = null): self
    {
        $messages = [];
        if ($system !== null && $system !== '') {
            $messages[] = ChatMessage::system($system);
        }
        $messages[] = ChatMessage::user($user);

        return new self($messages);
    }

    public function with(array $changes): self
    {
        return new self(
            $changes['messages'] ?? $this->messages,
            array_key_exists('maxTokens', $changes) ? $changes['maxTokens'] : $this->maxTokens,
            array_key_exists('temperature', $changes) ? $changes['temperature'] : $this->temperature,
            array_key_exists('thinking', $changes) ? $changes['thinking'] : $this->thinking,
            array_key_exists('effort', $changes) ? $changes['effort'] : $this->effort,
            $changes['jsonMode'] ?? $this->jsonMode,
            array_key_exists('tools', $changes) ? $changes['tools'] : $this->tools,
            array_key_exists('toolChoice', $changes) ? $changes['toolChoice'] : $this->toolChoice,
        );
    }

    public function needsVision(): bool
    {
        foreach ($this->messages as $m) {
            if ($m->hasImages()) {
                return true;
            }
        }

        return false;
    }
}
