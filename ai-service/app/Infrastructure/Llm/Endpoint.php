<?php

namespace App\Infrastructure\Llm;

/**
 * 一个模型端点：哪家（provider）、哪个型号（model）。id 就是配置里的写法：legacy、kimi:kimi-k3.1-pro。
 *
 * legacy = 原来的 DeepSeekClient 单例（AI_PROVIDER 决定是 DeepSeek 还是智谱）；它的型号由它自己的配置决定，model 留空。
 */
final class Endpoint
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly string $model,
        public readonly string $label,
    ) {}

    public static function parse(string $raw, array $providers, string $legacyLabel = 'DeepSeek'): ?self
    {
        $raw = trim($raw);
        if ($raw === '' ) {
            return null;
        }
        if ($raw === 'legacy') {
            return new self('legacy', 'legacy', '', $legacyLabel);
        }
        if (! str_contains($raw, ':')) {
            return null;
        }
        [$provider, $model] = array_map('trim', explode(':', $raw, 2));
        if ($provider === '' || $model === '' || ! isset($providers[$provider])) {
            return null;
        }

        return new self($provider.':'.$model, $provider, $model, (string) ($providers[$provider]['label'] ?? $provider));
    }

    public function isLegacy(): bool
    {
        return $this->provider === 'legacy';
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'provider' => $this->provider, 'model' => $this->model, 'label' => $this->label];
    }
}
