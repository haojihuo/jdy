<?php

namespace App\Llm;

/** 一个型号怎么接：哪家、地址、密钥、请求参数的风格、思考力度、一次最多出多少 token。 */
final class ModelSpec
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly string $providerLabel,
        /** kimi | qwen | zhipu */
        public readonly string $style,
        public readonly string $baseUrl,
        public readonly string $key,
        public readonly string $effort,
        public readonly int $maxTokens,
        public readonly bool $vision,
    ) {}

    public function url(): string
    {
        return $this->baseUrl.'/chat/completions';
    }
}
