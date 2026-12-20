<?php

namespace App\Llm;

/**
 * 把与厂商无关的 ChatRequest 拼成各家 OpenAI 兼容口能接受的 JSON。
 * 差异全部收敛在这里（方案 §8.3「协议与接入要点」）。
 */
final class PayloadShaper
{
    /** @return array<string, mixed> */
    public function shape(ModelSpec $spec, string $thinkingStyle, ChatRequest $req): array
    {
        $payload = [
            'model' => $spec->id,
            'messages' => array_map(fn (ChatMessage $m) => $m->toArray($spec->preserveReasoning), $req->messages),
            'stream' => false,
        ];

        if ($req->maxTokens !== null) {
            // 各家都把思考 token 算进 max_tokens：glm-5.3 始终思考，给 64 个 token 会被思考吃光、content 为空（finish=length）。
            // 所以请求里的 maxTokens 语义是「正文预算」，真正发出去的 max_tokens 要再加一段思考余量。
            $payload['max_tokens'] = $this->wantsThinking($spec, $req)
                ? $req->maxTokens + $this->reasoningHeadroom($req->effort)
                : $req->maxTokens;
            // 智谱函数调用时 max_tokens 保守封顶 16k（工具调用正文用不了更多；1210 的真正原因是空 properties，见下）
            if ($req->tools && $thinkingStyle === 'zhipu' && $payload['max_tokens'] > 16384) {
                $payload['max_tokens'] = 16384;
            }
        }
        if ($req->temperature !== null && ! $spec->fixedSampling) {
            $payload['temperature'] = $req->temperature;
        }
        if ($req->jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }
        if ($req->tools) {
            // 兜底：parameters.properties 为空数组会被编码成 []，智谱按 JSON Schema 严格校验直接 1210，统一转成 {}
            $payload['tools'] = array_map(function (array $t): array {
                if (isset($t['function']['parameters']) && is_array($t['function']['parameters']) && (($t['function']['parameters']['properties'] ?? null) === [])) {
                    $t['function']['parameters']['properties'] = new \stdClass;
                }

                return $t;
            }, $req->tools);
            if ($req->toolChoice !== null) {
                $payload['tool_choice'] = $req->toolChoice;
            }
        }

        $this->applyThinking($payload, $spec, $thinkingStyle, $req);

        return $payload;
    }

    /** 想不想思考：请求没说就按模型默认（always -> 开；switchable -> 开；none -> 关）；always/none 不受请求影响 */
    public function wantsThinking(ModelSpec $spec, ChatRequest $req): bool
    {
        if ($spec->thinking === 'always') {
            return true;
        }
        if ($spec->thinking === 'none') {
            return false;
        }

        return $req->thinking ?? true;
    }

    /** 思考余量（token）：按档位；可在 config/models.php 的 reasoning_headroom 覆盖 */
    public function reasoningHeadroom(?string $effort): int
    {
        $table = (array) config('models.reasoning_headroom', []);
        $default = ['low' => 2048, 'high' => 8192, 'max' => 16384, 'default' => 4096];
        $t = $table + $default;

        return (int) ($t[$effort ?? 'default'] ?? $t['default']);
    }

    /** @param array<string, mixed> $payload */
    private function applyThinking(array &$payload, ModelSpec $spec, string $style, ChatRequest $req): void
    {
        $want = $this->wantsThinking($spec, $req);
        $effort = $req->effort;
        // 国内各家都没有 medium 档：zhipu / kimi 归到 low，deepseek 归到 high（下面各自再收口）
        if ($effort === 'medium') {
            $effort = $style === 'deepseek' ? 'high' : 'low';
        }

        switch ($style) {
            case 'deepseek':
                $payload['thinking'] = ['type' => $want ? 'enabled' : 'disabled'];
                if ($want && $effort !== null && $spec->effort) {
                    // DeepSeek 只认 high / max
                    $payload['reasoning_effort'] = $effort === 'low' ? 'high' : $effort;
                }
                break;

            case 'zhipu':
                // glm-5.3 系：始终思考，thinking.type 只能 enabled；档位 low / high / max
                $payload['thinking'] = ['type' => $want ? 'enabled' : 'disabled'];
                if ($spec->thinking === 'always') {
                    $payload['thinking'] = ['type' => 'enabled'];
                }
                if ($effort !== null && $spec->effort) {
                    $payload['reasoning_effort'] = $effort;
                }
                break;

            case 'kimi':
                if ($spec->id === 'kimi-k3') {
                    // 只认顶层 reasoning_effort（low / high / max，默认 max）
                    if ($effort !== null) {
                        $payload['reasoning_effort'] = $effort;
                    }
                } elseif ($spec->thinking === 'always') {
                    // k2.7-code：什么都不传（传 disabled 会报错）
                } else {
                    // k2.6：thinking.type enabled / disabled
                    $payload['thinking'] = ['type' => $want ? 'enabled' : 'disabled'];
                }
                break;

            case 'ark':
                $payload['thinking'] = ['type' => $want ? 'enabled' : 'disabled'];
                break;

            case 'qwen':
                $payload['enable_thinking'] = $want;
                break;

            default:
                // 未知风格：不传任何思考参数
                break;
        }
    }
}
