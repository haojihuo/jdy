<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** 时间口径统一按北京时间（P1 §10.17）：日计数 00:00 切换，月计数按自然月 */
final class Clock
{
    public const TZ = 'Asia/Shanghai';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    /** 别的服务给的时间（可能带时区）换成入库用的北京时间；没有或认不出就用现在 */
    public static function db(?string $at): string
    {
        try {
            return ($at === null || $at === '' ? self::now() : CarbonImmutable::parse($at, self::TZ)->setTimezone(self::TZ))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return self::now()->format('Y-m-d H:i:s');
        }
    }

    public static function today(): string
    {
        return self::now()->format('Y-m-d');
    }

    /** 计数周期键：DAILY → D20261207，MONTHLY → M202612，其他（STOCK）→ STOCK */
    public static function periodKey(string $type, ?CarbonImmutable $at = null): string
    {
        $at ??= self::now();

        return match ($type) {
            'DAILY' => 'D'.$at->format('Ymd'),
            'MONTHLY' => 'M'.$at->format('Ym'),
            default => 'STOCK',
        };
    }

    public static function json(mixed $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    /** @return array<mixed> */
    public static function decode(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $v = json_decode($raw, true);

        return is_array($v) ? $v : [];
    }
}
