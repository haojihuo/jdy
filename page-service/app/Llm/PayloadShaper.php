<?php

namespace App\Llm;

/**
 * 把「对话 + 工具」拼成各家 OpenAI 兼容口收的 JSON。三家的差别都收在这里（探查文档 §8.2，实测用的就是这一套）。
 *
 * 共同的：model、messages、tools、stream=true；不传 temperature / top_p（Kimi 不让传）；
 * **不传 tool_choice**（= auto）——Kimi 思考开着时指定某个函数会回 400，要它按步骤走靠系统提示加服务器端的校验。
 * 对话记录原样带：assistant 消息里的 reasoning_content、tool_calls 不动（三家都要求带回，换厂商时原样带也接得上）。
 */
final class PayloadShaper
{
    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @return array<string, mixed>
     */
    public function shape(ModelSpec $spec, array $messages, array $tools): array
    {
        $payload = [
            'model' => $spec->id,
            'messages' => array_map([$this, 'message'], $messages),
            'stream' => true,
        ];
        if ($tools !== []) {
            $payload['tools'] = array_map([$this, 'tool'], $tools);
        }

        switch ($spec->style) {
            case 'kimi':
                // 别用缺省的 131,072：Kimi 算限流时把它也算进去
                $payload['max_completion_tokens'] = $spec->maxTokens;
                $payload['reasoning_effort'] = $spec->effort;
                $payload['stream_options'] = ['include_usage' => true];
                break;

            case 'qwen':
                $payload['max_tokens'] = $spec->maxTokens;
                $payload['enable_thinking'] = true;
                $payload['preserve_thinking'] = true;
                $payload['reasoning_effort'] = $spec->effort === 'max' ? 'xhigh' : $spec->effort;
                $payload['stream_options'] = ['include_usage' => true];
                break;

            case 'zhipu':
                // 带工具时保守封顶 16,384（现有代码留下的做法，探查时没复现它要防的那个 400，留着无妨）
                $payload['max_tokens'] = $tools !== [] ? min($spec->maxTokens, 16384) : $spec->maxTokens;
                $payload['thinking'] = ['type' => 'enabled', 'clear_thinking' => false];
                $payload['reasoning_effort'] = $spec->effort;
                if ($tools !== []) {
                    $payload['tool_stream'] = true;
                }
                break;

            default:
                $payload['max_tokens'] = $spec->maxTokens;
                break;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $m
     * @return array<string, mixed>
     */
    private function message(array $m): array
    {
        // 带工具调用又没正文的 assistant 消息：content 给 null，不是空串
        if (($m['role'] ?? '') === 'assistant' && ! empty($m['tool_calls']) && ($m['content'] ?? '') === '') {
            $m['content'] = null;
        }

        return $m;
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private function tool(array $t): array
    {
        // 没有参数的工具：properties 是空数组会被编成 []，智谱按 JSON Schema 严格校验直接报错，统一成 {}
        if (isset($t['function']['parameters']) && is_array($t['function']['parameters']) && ($t['function']['parameters']['properties'] ?? null) === []) {
            $t['function']['parameters']['properties'] = new \stdClass;
        }

        return $t;
    }
}
