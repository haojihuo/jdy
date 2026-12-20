<?php

namespace App\Jdy2Formula;

/** 核对日志：一行一条 JSON，按天分文件。只写字段 id 和差多少，不写字段的值 */
final class FormulaLog
{
    public static function write(array $entry): void
    {
        $base = trim((string) config('jdy2_formula.log_path', ''));
        if ($base === '') {
            return;
        }
        $file = $base.'-'.date('Y-m-d').'.log';
        if (! is_file($file)) {
            self::prune($base);
        }
        @file_put_contents($file, json_encode(['at' => date('c')] + $entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<string> */
    public static function files(string $base, int $days): array
    {
        $from = date('Y-m-d', time() - max(0, $days - 1) * 86400);

        return array_values(array_filter(self::all($base), static fn (string $f): bool => substr($f, -14, 10) >= $from));
    }

    /** @return list<string> */
    private static function all(string $base): array
    {
        return $base === '' ? [] : array_values(array_filter(glob($base.'-*.log') ?: [], static fn (string $f): bool => preg_match('/-\d{4}-\d\d-\d\d\.log$/D', $f) === 1));
    }

    private static function prune(string $base): void
    {
        $before = date('Y-m-d', time() - max(7, (int) config('jdy2_formula.log_days', 30)) * 86400);
        foreach (self::all($base) as $f) {
            if (substr($f, -14, 10) < $before) {
                @unlink($f);
            }
        }
    }
}
