<?php

namespace App\Modules\Score\Services;

/**
 * P4 §1.2 的纯函数（无数据库），单测直接覆盖：
 *   Total = clamp(Base + min(B, B_max) − P, 0, 100)
 *   Base  = Σ wᵢ·Dᵢ / Σ wᵢ（只算适用维度）
 *   u_raw = clamp((x − bad)/(good − bad), 0, 1)×100；规模类 min(100, 100·ln(1+x)/ln(1+x_good))
 *   u     = (n·u_raw + k·prior)/(n + k)，k = n_min；n = 0 → prior
 *   f(age)= 1（≤ T_full）→ 线性衰减到 0（T_full + T_decay）
 */
final class Formula
{
    public static function clamp(float $v, float $lo, float $hi): float
    {
        return max($lo, min($hi, $v));
    }

    public static function linear(float $x, float $good, float $bad): float
    {
        if ($good == $bad) {
            return $x >= $good ? 100.0 : 0.0;
        }

        return self::clamp(($x - $bad) / ($good - $bad), 0, 1) * 100;
    }

    public static function log(float $x, float $xGood): float
    {
        if ($xGood <= 0) {
            return 0.0;
        }

        return min(100.0, 100 * log(1 + max(0, $x)) / log(1 + $xGood));
    }

    /** 小样本收缩（贝叶斯）：n 越小越靠近 prior */
    public static function shrink(float $uRaw, int $n, int $nMin, float $prior): float
    {
        if ($n <= 0) {
            return $prior;
        }
        if ($nMin <= 0) {
            return $uRaw;
        }

        return ($n * $uRaw + $nMin * $prior) / ($n + $nMin);
    }

    /** 衰减系数；$ageDays 可为小数 */
    public static function decay(float $ageDays, int $fullDays, int $decayDays): float
    {
        if ($ageDays <= $fullDays) {
            return 1.0;
        }
        if ($decayDays <= 0) {
            return 0.0;
        }
        $f = 1 - ($ageDays - $fullDays) / $decayDays;

        return self::clamp($f, 0, 1);
    }

    /** @param list<array{weight:float, score:float, applicable:bool}> $dims */
    public static function base(array $dims, float $prior = 70): float
    {
        $sw = 0.0;
        $s = 0.0;
        foreach ($dims as $d) {
            if (! $d['applicable'] || $d['weight'] <= 0) {
                continue;
            }
            $sw += $d['weight'];
            $s += $d['weight'] * $d['score'];
        }

        return $sw > 0 ? $s / $sw : $prior;
    }

    public static function total(float $base, float $bonus, float $penalty, float $bMax): float
    {
        return round(self::clamp($base + min($bonus, $bMax) - $penalty, 0, 100), 2);
    }

    /** @param array{S:float, A:float, B:float, C:float} $bands */
    public static function band(float $total, array $bands): string
    {
        foreach (['S', 'A', 'B', 'C'] as $b) {
            if ($total >= (float) ($bands[$b] ?? 0)) {
                return $b;
            }
        }

        return 'D';
    }

    /** 贝叶斯星级：(C·m + Σw·s)/(C + Σw) */
    public static function bayesStars(array $weightedStars, float $c, float $m): float
    {
        $sw = 0.0;
        $s = 0.0;
        foreach ($weightedStars as [$w, $stars]) {
            $sw += $w;
            $s += $w * $stars;
        }

        return ($c * $m + $s) / ($c + $sw);
    }

    public static function median(array $xs): ?float
    {
        if ($xs === []) {
            return null;
        }
        sort($xs);
        $n = count($xs);
        $mid = intdiv($n, 2);

        return $n % 2 ? (float) $xs[$mid] : ((float) $xs[$mid - 1] + (float) $xs[$mid]) / 2;
    }
}
