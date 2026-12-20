<?php

namespace App\Billing\Cost;

/** 成本核算的金额：库里一律「微元」（1 元 = 1,000,000），接口回「元」（保留 4 位小数）给页面 */
final class Money
{
    public const PER_YUAN = 1_000_000;

    public static function micros(float|int|string $yuan): int
    {
        return (int) round(((float) $yuan) * self::PER_YUAN);
    }

    public static function yuan(int|float $micros, int $scale = 4): float
    {
        return round(((float) $micros) / self::PER_YUAN, $scale);
    }

    /** 倍数 = 收入 ÷ 成本；成本为 0 时回 null（页面显示「—」） */
    public static function multiple(int|float $revenueMicros, int|float $costMicros): ?float
    {
        return $costMicros > 0 ? round($revenueMicros / $costMicros, 2) : null;
    }

    /** 毛利率 = (收入 − 成本) ÷ 收入；收入为 0 时回 null */
    public static function marginRate(int|float $revenueMicros, int|float $costMicros): ?float
    {
        return $revenueMicros > 0 ? round(($revenueMicros - $costMicros) / $revenueMicros, 4) : null;
    }
}
