<?php

namespace App\Domain\CubeBuild\Contracts;

/** replan 的返回：换一版 / 照原来的继续 / 拿不准，问人 */
final class ReplanResult
{
    /** @param array<string, mixed>|null $batch  @param list<string> $changes 人改了什么，大白话 */
    private function __construct(public readonly ?array $batch, public readonly ?string $question, public readonly array $changes) {}

    /** @param array<string, mixed> $batch 只写还要做的步骤；已经做好的不用再写  @param list<string> $changes */
    public static function batch(array $batch, array $changes = []): self
    {
        return new self($batch, null, $changes);
    }

    /** @param list<string> $changes */
    public static function keep(array $changes = []): self
    {
        return new self(null, null, $changes);
    }

    /** @param list<string> $changes */
    public static function ask(string $question, array $changes = []): self
    {
        return new self(null, $question, $changes);
    }
}
