<?php

namespace App\Tools\Runtime;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Tools\Definition\ToolDefinition;

/**
 * 按工具档位 + 是否带图决定用哪个模型、什么调用参数。
 *
 *  auto：有图 → vision；否则 fast
 *  vision 模型没配 → 带图工具直接报「未配置视觉模型」（不能静默退化成只看文字）
 */
class ModelRouter
{
    public function __construct(private readonly DeepSeekClient $client, private readonly VisionProvider $vision) {}

    /** @return array{model: string, tier: string, json: bool, options: array<string, mixed>} */
    public function route(ToolDefinition $def, bool $hasImages): array
    {
        $tier = $def->logic->modelTier;
        if ($tier === 'auto') {
            $tier = $hasImages ? 'vision' : 'fast';
        }
        if ($hasImages && $tier !== 'vision') {
            // 带图但用户选了文字档：仍得用能看图的模型
            $tier = 'vision';
        }

        $options = [
            'temperature' => $def->logic->temperature ?? (float) config('tools.temperature', 0.1),
            'max_tokens' => (int) config('tools.max_tokens', 4096),
        ];

        switch ($tier) {
            case 'vision':
                $model = $this->vision->model();
                if ($model === '') {
                    throw ToolException::unavailable('当前模型供应商未配置视觉模型（AI_TOOL_VISION_MODEL / ZHIPU_API_KEY），带图片的'.\App\Domain\Generation\ExtWords::tool().'暂不可用');
                }
                // 视觉模型大多不支持 response_format，靠提示词约束 + 宽松解析；vision=true → ToolRunner 用看图客户端
                return ['model' => $model, 'tier' => $tier, 'json' => false, 'vision' => true, 'options' => $options + ['model' => $model]];
            case 'thinking':
                $model = trim((string) config('tools.thinking_model', '')) ?: $this->client->reasonerModel();

                return ['model' => $model, 'tier' => $tier, 'json' => false, 'options' => ['model' => $model, 'reasoner' => true, 'max_tokens' => $options['max_tokens'] * 2]];
            default:
                $model = trim((string) config('tools.fast_model', '')) ?: $this->client->defaultModel();

                return ['model' => $model, 'tier' => 'fast', 'json' => true, 'options' => $options + ['model' => $model]];
        }
    }

    /** 估算：这次调用大约多少点（按输入字符 / 图片数粗估 token，再按模型系数折点） */
    public function estimatePoints(array $route, ResolvedInputs $inputs, ToolDefinition $def): float
    {
        $chars = array_sum(array_map('mb_strlen', $inputs->texts)) + mb_strlen($def->logic->system) + mb_strlen($def->logic->template) + 800;
        foreach ($def->logic->knowledge as $k) {
            $chars += mb_strlen($k['text']);
        }
        $tokens = (int) ceil($chars / 1.5) + count($inputs->images) * 1200 + count($def->outputs) * 30 + 200;
        $points = \App\Billing\Points::fromConfig();
        $usage = new \App\Infrastructure\DeepSeek\TokenUsage($tokens, 0, $tokens, 0);

        return max(0.01, round($points->calculate($usage, $route['model']), 2));
    }
}
