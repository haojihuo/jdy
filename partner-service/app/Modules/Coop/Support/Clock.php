<?php

namespace App\Modules\Coop\Support;

use Carbon\CarbonImmutable;

/** 时限计算（北京时间）。答复时限默认 48 小时、周六日顺延（P3 Q5；一期不处理法定节假日） */
final class Clock
{
    public const TZ = 'Asia/Shanghai';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    /** 从 $start 起加 $seconds 秒「工作时间」；$skipWeekend=false 时就是自然时 */
    public static function addSeconds(CarbonImmutable $start, int $seconds, bool $skipWeekend): CarbonImmutable
    {
        $t = $start->setTimezone(self::TZ);
        if (! $skipWeekend) {
            return $t->addSeconds($seconds);
        }
        // 去掉微秒：否则「到零点的秒数」被取整后差一点到不了零点，之后每步都是 0 秒，
        // 循环耗尽保护次数，结果停在当天 23:59:59（Y 演练发现：48 小时时限变成当天截止）
        $t = $t->setMicrosecond(0);
        $left = $seconds;
        $guard = 0;
        while ($left > 0 && $guard++ < 1000) {
            if ($t->isWeekend()) {
                $t = $t->next(CarbonImmutable::MONDAY)->startOfDay();

                continue;
            }
            $toMidnight = $t->diffInSeconds($t->addDay()->startOfDay(), true);
            $step = (int) min($left, $toMidnight);
            $t = $t->addSeconds($step);
            $left -= $step;
        }

        return $t;
    }

    /** 两个时刻之间的工作秒数（用于「剩 50%」提醒、响应时长统计） */
    public static function workSecondsBetween(CarbonImmutable $a, CarbonImmutable $b, bool $skipWeekend): int
    {
        $a = $a->setTimezone(self::TZ);
        $b = $b->setTimezone(self::TZ);
        if ($b <= $a) {
            return 0;
        }
        if (! $skipWeekend) {
            return (int) $a->diffInSeconds($b, true);
        }
        $sum = 0;
        $t = $a;
        $guard = 0;
        while ($t < $b && $guard++ < 2000) {
            $next = $t->addDay()->startOfDay();
            $end = $next < $b ? $next : $b;
            if (! $t->isWeekend()) {
                $sum += (int) $t->diffInSeconds($end, true);
            }
            $t = $end;
        }

        return $sum;
    }

    /** 本周一 00:00（企业每周收邀约上限按自然周计） */
    public static function weekStart(): CarbonImmutable
    {
        return self::now()->startOfWeek(CarbonImmutable::MONDAY);
    }

    public static function monthStart(): CarbonImmutable
    {
        return self::now()->startOfMonth();
    }

    public static function dayStart(): CarbonImmutable
    {
        return self::now()->startOfDay();
    }

    public static function fmt(?\DateTimeInterface $t): ?string
    {
        return $t ? CarbonImmutable::instance($t)->setTimezone(self::TZ)->format('Y-m-d H:i:s') : null;
    }

    public static function parse(?string $s): ?CarbonImmutable
    {
        return $s ? CarbonImmutable::parse($s, self::TZ) : null;
    }
}
