<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** 时间口径统一按北京时间；JSON 编解码小工具 */
final class Clock
{
    public const TZ = 'Asia/Shanghai';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    public static function today(): string
    {
        return self::now()->format('Y-m-d');
    }

    /** 数据库时间串（与 now() 同口径） */
    public static function ts(?CarbonImmutable $at = null): string
    {
        return ($at ?? self::now())->format('Y-m-d H:i:s');
    }

    public static function parse(?string $v): ?CarbonImmutable
    {
        return $v === null || $v === '' ? null : CarbonImmutable::parse($v, self::TZ);
    }

    /**
     * 别的服务给的时间（ISO 8601 带时区，如 billing 的 paid_at「2026-12-10T04:06:06+08:00」）→ 本服务数据库时间串（应用时区）。
     * 不能把带偏移的串原样写 DATETIME：MySQL 8 会按会话时区（服务器 SYSTEM = EST）换算，结果比应用时区差 13 小时（F3，E07 P2-4）。
     * 解析不了返回 null。
     */
    public static function toDb(mixed $v): ?string
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($v, self::TZ)->setTimezone(self::TZ)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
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
