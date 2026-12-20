<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Stage;

interface StagePrompt
{
    public function stage(): Stage;

    /** @param array<string, mixed> $context */
    public function system(array $context): string;

    /** @param array<string, mixed> $context */
    public function user(array $context): string;

    /**
     * 该阶段的调用参数（温度、是否用推理模型、max_tokens 等）。
     *
     * @return array<string, mixed>
     */
    public function options(array $context): array;
}
