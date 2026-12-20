<?php

namespace App\SitePartnerKit\Package;

/**
 * 校验问题收集器（Q2-包格式 §7.1 data.errors / data.warnings）。每条 {file, line?, path?, code, message}。
 * 上限 200 条：恶意包一次触发几万条错误也只回前 200 条。
 */
final class KitIssues
{
    public const MAX = 200;

    /** @var list<array<string, mixed>> */
    public array $errors = [];

    /** @var list<array<string, mixed>> */
    public array $warnings = [];

    public function error(string $code, string $message, ?string $file = null, ?int $line = null, ?string $path = null): void
    {
        if (count($this->errors) < self::MAX) {
            $this->errors[] = self::row($code, $message, $file, $line, $path);
        }
    }

    public function warn(string $code, string $message, ?string $file = null, ?int $line = null, ?string $path = null): void
    {
        if (count($this->warnings) < self::MAX) {
            $this->warnings[] = self::row($code, $message, $file, $line, $path);
        }
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    public function errorCount(): int
    {
        return count($this->errors);
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_values(array_unique(array_map(static fn (array $e): string => (string) $e['code'], $this->errors)));
    }

    private static function row(string $code, string $message, ?string $file, ?int $line, ?string $path): array
    {
        return array_filter([
            'file' => $file,
            'line' => $line,
            'path' => $path,
            'code' => $code,
            'message' => mb_substr($message, 0, 300),
        ], static fn ($v): bool => $v !== null);
    }
}
