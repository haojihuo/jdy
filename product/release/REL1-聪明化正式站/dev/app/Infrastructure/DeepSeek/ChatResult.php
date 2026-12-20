<?php

namespace App\Infrastructure\DeepSeek;

class ChatResult
{
    public function __construct(
        public readonly string $content,
        public readonly TokenUsage $usage,
        public readonly string $model,
        /** 思考模式下的思维链。生成链路只用于排查；问数 Agent 会逐字推给前端，并在带 tools 的多轮里原样回传 */
        public readonly ?string $reasoningContent = null,
        public readonly ?string $finishReason = null,
        /**
         * 模型要求调用的工具（OpenAI 兼容格式）。
         *
         * @var list<array{id: string, type: string, function: array{name: string, arguments: string}}>
         */
        public readonly array $toolCalls = [],
    ) {}

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }

    /**
     * 还原成可以追加进 messages 的 assistant 消息。
     *
     * 带 tools 的请求里 DeepSeek 要求把 reasoning_content 原样传回（缺了会 400），所以这里一并带上。
     *
     * @return array<string, mixed>
     */
    public function toAssistantMessage(): array
    {
        $message = ['role' => 'assistant', 'content' => $this->content];

        if ($this->reasoningContent !== null && $this->reasoningContent !== '') {
            $message['reasoning_content'] = $this->reasoningContent;
        }

        if ($this->toolCalls !== []) {
            $message['tool_calls'] = $this->toolCalls;
        }

        return $message;
    }

    /**
     * JSON Mode 下把 content 解析成数组。
     *
     * @throws DeepSeekException
     */
    public function json(): array
    {
        $decoded = json_decode($this->content, true);

        // 思考档的型号偶尔会给 JSON 套一层代码块：脱掉再解析一次，不值得为此重来一轮
        if (! is_array($decoded) && preg_match('/^\s*```(?:json)?\s*(\{.*\})\s*```\s*$/su', $this->content, $m) === 1) {
            $decoded = json_decode($m[1], true);
        }

        if (! is_array($decoded)) {
            throw DeepSeekException::notJson($this->content);
        }

        return $decoded;
    }

    /** finish_reason=length 说明输出被 max_tokens 截断，JSON 必然不完整 */
    public function wasTruncated(): bool
    {
        return $this->finishReason === 'length';
    }
}
