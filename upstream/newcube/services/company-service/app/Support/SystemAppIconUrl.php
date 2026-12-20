<?php

namespace App\Support;

/**
 * system_apps.icon：入库存相对路径，出参拼 OSS_PUBLIC_URL。
 */
class SystemAppIconUrl
{
    public static function normalizeForStorage(?string $icon): ?string
    {
        if ($icon === null) {
            return null;
        }

        $trimmed = trim($icon);
        if ($trimmed === '') {
            return null;
        }

        if (self::isAbsoluteUrl($trimmed)) {
            $path = parse_url($trimmed, PHP_URL_PATH);
            if (is_string($path) && str_starts_with($path, '/storage/')) {
                return $path;
            }

            return $trimmed;
        }

        if (str_starts_with($trimmed, '/storage/')) {
            return $trimmed;
        }

        return '/storage/'.ltrim($trimmed, '/');
    }

    public static function expandForResponse(?string $stored): ?string
    {
        if ($stored === null) {
            return null;
        }

        $trimmed = trim($stored);
        if ($trimmed === '') {
            return null;
        }

        $base = self::publicBaseUrl();
        if ($base === '') {
            return $trimmed;
        }

        if (self::isAbsoluteUrl($trimmed)) {
            $path = parse_url($trimmed, PHP_URL_PATH);
            if (is_string($path) && str_starts_with($path, '/storage/')) {
                return $base.$path;
            }

            return $trimmed;
        }

        if (str_starts_with($trimmed, '/storage/')) {
            return $base.$trimmed;
        }

        return $base.'/storage/'.ltrim($trimmed, '/');
    }

    private static function publicBaseUrl(): string
    {
        return (string) config('oss.public_url', '');
    }

    private static function isAbsoluteUrl(string $value): bool
    {
        return str_starts_with($value, 'http://') || str_starts_with($value, 'https://');
    }
}
