<?php

namespace App\SiteMarket\Market;

/** 主题键 / 区块类型键的格式（同 S1 ThemeRegistry::KEY_PATTERN、SectionRegistry::TYPE_PATTERN） */
final class ItemKey
{
    public const KINDS = ['theme', 'section'];

    public static function valid(string $kind, string $key): bool
    {
        return match ($kind) {
            'theme' => preg_match('/^[a-z][a-z0-9-]{1,40}$/', $key) === 1,
            'section' => preg_match('/^[a-z][a-z0-9_]{1,40}$/', $key) === 1,
            default => false,
        };
    }
}
