<?php

namespace App\Domain\CubeBuild\Contracts;

/** nextBatches 的返回：新画好的几批、后面还有没有、没有新批时在等什么 */
final class PlanChunk
{
    /** @param list<array<string, mixed>> $batches */
    public function __construct(
        public readonly array $batches = [],
        public readonly bool $complete = false,
        public readonly string $waitText = '正在画下一张表单的图纸',
    ) {}
}
