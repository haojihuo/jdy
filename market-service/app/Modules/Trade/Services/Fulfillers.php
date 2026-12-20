<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Contracts\LineFulfiller;

/** fulfill_type → LineFulfiller 类名注册表（契约 §4.2）。没注册的类型：行停在 PENDING，等对应包上线后由兜底任务重新派发 */
final class Fulfillers
{
    /** @var array<string, class-string<LineFulfiller>> */
    private static array $map = [];

    public static function register(string $fulfillType, string $class): void
    {
        self::$map[strtoupper($fulfillType)] = $class;
    }

    public static function get(string $fulfillType): ?LineFulfiller
    {
        $c = self::$map[strtoupper($fulfillType)] ?? null;

        return $c === null ? null : app($c);
    }

    public static function has(string $fulfillType): bool
    {
        return isset(self::$map[strtoupper($fulfillType)]);
    }
}
