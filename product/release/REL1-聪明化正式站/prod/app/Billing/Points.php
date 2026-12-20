<?php

namespace App\Billing;

use App\Infrastructure\DeepSeek\TokenUsage;

/**
 * token → 点数。1 点 = tokens_per_point 个 token，按模型系数加权（config deepseek.quota）。
 * 系数放配置：模型降价 / 换模型直接改配置，账本同时留原始 token，可追溯重算。
 */
final class Points
{
    /** @param  array<string, float>  $multipliers 模型名正则 → 系数 */
    public function __construct(
        private readonly int $tokensPerPoint = 1000,
        private readonly array $multipliers = [],
        private readonly float $cacheHitWeight = 0.25,
    ) {}

    public static function fromConfig(): self
    {
        $cfg = (array) config('deepseek.quota', []);

        return new self(
            max(1, (int) ($cfg['tokens_per_point'] ?? 1000)),
            is_array($cfg['multipliers'] ?? null) ? $cfg['multipliers'] : [],
            min(1.0, max(0.0, (float) ($cfg['cache_hit_weight'] ?? 0.25))),
        );
    }

    public function multiplier(string $model): float
    {
        foreach ($this->multipliers as $pattern => $factor) {
            if (@preg_match($pattern, $model) === 1) {
                return max(0.0, (float) $factor);
            }
        }

        return 1.0;
    }

    /**
     * 命中上下文缓存的 prompt token 只按 cache_hit_weight 计（DeepSeek 对缓存命中按约 1/10 计价；
     * 问数一轮 70% 以上是缓存命中的语义卡，不打折会把一轮问数算成 20 多点）。
     */
    public function calculate(TokenUsage $usage, string $model): float
    {
        $cached = max(0, min($usage->cacheHitTokens, $usage->promptTokens));
        $billable = $usage->totalTokens - $cached + $cached * $this->cacheHitWeight;

        return round($billable * $this->multiplier($model) / $this->tokensPerPoint, 4);
    }

    /** 折算后的计费 token（账本里 total_tokens 仍记原始值，可追溯重算） */
    public function billableTokens(TokenUsage $usage): int
    {
        $cached = max(0, min($usage->cacheHitTokens, $usage->promptTokens));

        return (int) round($usage->totalTokens - $cached + $cached * $this->cacheHitWeight);
    }

    public function tokensPerPoint(): int
    {
        return $this->tokensPerPoint;
    }
}
