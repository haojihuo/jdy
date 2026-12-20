<?php

namespace App\Llm;

final class ModelSpec
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        /** always | switchable | none */
        public readonly string $thinking,
        public readonly bool $effort,
        public readonly bool $vision,
        public readonly int $context,
        public readonly bool $fixedSampling,
        public readonly bool $preserveReasoning,
        public readonly bool $enabled,
    ) {}

    /** @param array<string, mixed> $cfg */
    public static function fromConfig(string $id, array $cfg): self
    {
        return new self(
            $id,
            (string) $cfg['provider'],
            (string) ($cfg['thinking'] ?? 'none'),
            (bool) ($cfg['effort'] ?? false),
            (bool) ($cfg['vision'] ?? false),
            (int) ($cfg['context'] ?? 128000),
            (bool) ($cfg['fixed_sampling'] ?? false),
            (bool) ($cfg['preserve_reasoning'] ?? false),
            (bool) ($cfg['enabled'] ?? true),
        );
    }
}
