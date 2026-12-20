<?php

namespace App\Llm;

/**
 * 一条对话消息。content 可以是字符串，也可以是多模态内容块数组
 * （[{type:text,text:..},{type:image_url,image_url:{url:..}}]，OpenAI 兼容格式）。
 * reasoning 只对 assistant 消息有意义：Kimi K3 / K2.7-code 要求多轮把它原样回传。
 */
final class ChatMessage
{
    /**
     * @param  string|array<int, array<string, mixed>>  $content
     * @param  array<int, array<string, mixed>>|null  $toolCalls
     */
    public function __construct(
        public readonly string $role,
        public readonly string|array $content,
        public readonly ?string $reasoning = null,
        public readonly ?array $toolCalls = null,
        public readonly ?string $toolCallId = null,
        public readonly ?string $name = null,
    ) {}

    public static function system(string $text): self
    {
        return new self('system', $text);
    }

    public static function user(string $text): self
    {
        return new self('user', $text);
    }

    /**
     * 文本 + 若干图片（URL 或 data:image/...;base64,...）。
     *
     * @param  list<string>  $imageUrls
     */
    public static function userWithImages(string $text, array $imageUrls): self
    {
        $blocks = [['type' => 'text', 'text' => $text]];
        foreach ($imageUrls as $url) {
            $blocks[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
        }

        return new self('user', $blocks);
    }

    public static function assistant(string $text, ?string $reasoning = null, ?array $toolCalls = null): self
    {
        return new self('assistant', $text, $reasoning, $toolCalls);
    }

    public static function tool(string $toolCallId, string $content): self
    {
        return new self('tool', $content, null, null, $toolCallId);
    }

    public function hasImages(): bool
    {
        if (! is_array($this->content)) {
            return false;
        }
        foreach ($this->content as $block) {
            if (($block['type'] ?? '') === 'image_url') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function toArray(bool $withReasoning): array
    {
        $m = ['role' => $this->role, 'content' => $this->content];
        if ($this->role === 'assistant') {
            if ($withReasoning && $this->reasoning !== null) {
                $m['reasoning_content'] = $this->reasoning;
            }
            if ($this->toolCalls) {
                $m['tool_calls'] = $this->toolCalls;
                if ($this->content === '') {
                    $m['content'] = null;
                }
            }
        }
        if ($this->role === 'tool' && $this->toolCallId !== null) {
            $m['tool_call_id'] = $this->toolCallId;
        }
        if ($this->name !== null) {
            $m['name'] = $this->name;
        }

        return $m;
    }
}
