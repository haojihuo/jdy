<?php

namespace App\Infrastructure\DeepSeek;

/**
 * DeepSeek 用量。cache_hit / cache_miss 是 DeepSeek 特有的上下文缓存计数，
 * 命中缓存的 prompt token 单价低一个数量级，所以要分开记，方便后面算成本。
 */
class TokenUsage
{
    public function __construct(
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
        public readonly int $totalTokens = 0,
        public readonly int $cacheHitTokens = 0,
        public readonly int $cacheMissTokens = 0,
    ) {}

    public static function fromResponse(array $usage): self
    {
        $prompt = (int) ($usage['prompt_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? 0);

        return new self(
            promptTokens: $prompt,
            completionTokens: $completion,
            totalTokens: (int) ($usage['total_tokens'] ?? $prompt + $completion),
            // Kimi 把缓存命中放在顶层 cached_tokens（DeepSeek 用 prompt_cache_hit_tokens，智谱的 prompt_tokens_details 不在这里算，保持原样）
            cacheHitTokens: (int) ($usage['prompt_cache_hit_tokens'] ?? $usage['cached_tokens'] ?? 0),
            cacheMissTokens: (int) ($usage['prompt_cache_miss_tokens'] ?? 0),
        );
    }

    public static function zero(): self
    {
        return new self;
    }

    public function plus(self $other): self
    {
        return new self(
            promptTokens: $this->promptTokens + $other->promptTokens,
            completionTokens: $this->completionTokens + $other->completionTokens,
            totalTokens: $this->totalTokens + $other->totalTokens,
            cacheHitTokens: $this->cacheHitTokens + $other->cacheHitTokens,
            cacheMissTokens: $this->cacheMissTokens + $other->cacheMissTokens,
        );
    }

    public function toArray(): array
    {
        return [
            'prompt_tokens' => $this->promptTokens,
            'completion_tokens' => $this->completionTokens,
            'total_tokens' => $this->totalTokens,
            'cache_hit_tokens' => $this->cacheHitTokens,
            'cache_miss_tokens' => $this->cacheMissTokens,
        ];
    }

    public static function fromArray(?array $data): self
    {
        if (! $data) {
            return self::zero();
        }

        return new self(
            promptTokens: (int) ($data['prompt_tokens'] ?? 0),
            completionTokens: (int) ($data['completion_tokens'] ?? 0),
            totalTokens: (int) ($data['total_tokens'] ?? 0),
            cacheHitTokens: (int) ($data['cache_hit_tokens'] ?? 0),
            cacheMissTokens: (int) ($data['cache_miss_tokens'] ?? 0),
        );
    }
}
