<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * 时间口径（C0 §1）：对外一律 ISO 8601 带 +08:00；库里按 APP_TIMEZONE（Asia/Shanghai）存；审计 outbox 存 UTC。
 */
final class Times
{
    public const TZ = 'Asia/Shanghai';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    /** 解析各服务给的时间（ISO 8601 / Y-m-d H:i:s / Y-m-d），解析不了返回 null */
    public static function parse(mixed $v): ?CarbonImmutable
    {
        if (! is_string($v) || trim($v) === '' || strlen($v) > 40) {
            return null;
        }
        try {
            return CarbonImmutable::parse($v, self::TZ)->setTimezone(self::TZ);
        } catch (Throwable) {
            return null;
        }
    }

    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $d = $v instanceof \DateTimeInterface ? CarbonImmutable::instance($v) : self::parse((string) $v);

        return $d?->setTimezone(self::TZ)->toIso8601String();
    }

    /** 到期剩余天数（北京时间按日）：已过期为负；null = 永不过期 */
    public static function daysLeft(mixed $expiresAt): ?int
    {
        $d = $expiresAt instanceof \DateTimeInterface ? CarbonImmutable::instance($expiresAt)->setTimezone(self::TZ) : self::parse(is_string($expiresAt) ? $expiresAt : null);
        if ($d === null) {
            return null;
        }

        return (int) self::now()->startOfDay()->diffInDays($d->startOfDay(), false);
    }

    /** 库里存的字符串（Y-m-d H:i:s，北京时间） */
    public static function db(?CarbonImmutable $d): ?string
    {
        return $d?->setTimezone(self::TZ)->format('Y-m-d H:i:s');
    }
}
