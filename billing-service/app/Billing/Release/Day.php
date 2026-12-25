<?php

namespace App\Billing\Release;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/** 日期一律按北京时间的日历日算，只用程序时间，不用数据库时间（契约 67 §3）。 */
final class Day
{
    public const TZ = 'Asia/Shanghai';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(now())->setTimezone(self::TZ);
    }

    public static function today(): string
    {
        return self::now()->format('Y-m-d');
    }

    /** 库里存的时间（按应用时区写入）→ 北京日期 */
    public static function of(DateTimeInterface|string $at): string
    {
        return self::at($at)->format('Y-m-d');
    }

    public static function at(DateTimeInterface|string $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at, config('app.timezone'))->setTimezone(self::TZ);
    }

    public static function add(string $day, int $days): string
    {
        return CarbonImmutable::parse(substr($day, 0, 10), 'UTC')->addDays($days)->format('Y-m-d');
    }

    /** 从今天到那天还有几天；已过 = 负数 */
    public static function until(string $day, ?string $today = null): int
    {
        return (int) round((strtotime(substr($day, 0, 10).' UTC') - strtotime(($today ?? self::today()).' UTC')) / 86400);
    }

    public static function iso(DateTimeInterface|string|null $at): ?string
    {
        return $at === null ? null : self::at($at)->toIso8601String();
    }
}
