<?php

namespace App\Site\Config;

/**
 * 值格式（S1-接口 §2.1），校验器、渲染器、富文本过滤器共用同一套判断。
 */
final class Formats
{
    public const PAGE_KEY = '/^[a-z][a-z0-9-]{0,31}$/';

    public const SECTION_ID = '/^[a-z0-9][a-z0-9_-]{0,23}$/';

    public const FIELD_ID = '/^[A-Za-z0-9_\-]{1,128}$/';

    /** 去掉控制字符（保留换行 / 制表时 $keepNewline = true） */
    public static function stripControl(string $s, bool $keepNewline = false): string
    {
        $s = (string) preg_replace($keepNewline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $s);
        // 非法 UTF-8 整段不认
        return mb_check_encoding($s, 'UTF-8') ? $s : '';
    }

    public static function link(string $v): bool
    {
        $v = trim($v);
        if ($v === '' || strlen($v) > 500 || preg_match('/[\x00-\x20\x7F<>"\'`\\\\]/', $v) === 1) {
            return false;
        }
        if (preg_match('/^page:([a-z][a-z0-9-]{0,31})(#[a-z0-9][a-z0-9_-]{0,23})?$/', $v) === 1) {
            return true;
        }
        if (preg_match('/^#[a-z0-9][a-z0-9_-]{0,23}$/', $v) === 1) {
            return true;
        }
        if (preg_match('/^tel:[0-9+\-()]{3,30}$/', $v) === 1) {
            return true;
        }
        if (preg_match('/^mailto:[A-Za-z0-9._%+\-]{1,64}@[A-Za-z0-9.\-]{1,190}\.[A-Za-z]{2,24}$/', $v) === 1) {
            return true;
        }

        return self::httpUrl($v);
    }

    public static function httpUrl(string $v): bool
    {
        if (preg_match('~^https?://[^/\s?#]+~i', $v) !== 1) {
            return false;
        }
        $parts = parse_url($v);
        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', (string) $parts['host']) === 1;
    }

    public static function isExternal(string $v): bool
    {
        return preg_match('#^https?://#i', trim($v)) === 1;
    }

    public static function image(string $v): bool
    {
        $v = trim($v);
        if (preg_match('/^asset:[1-9][0-9]{0,17}$/', $v) === 1) {
            return true;
        }
        if (preg_match('#^static:(themes|sections)/[a-z0-9][a-z0-9_-]{0,40}/[A-Za-z0-9_\-/]{1,160}\.(png|jpe?g|webp|gif|svg)$#', $v) === 1) {
            return ! str_contains($v, '//') && ! str_contains($v, '/.');
        }

        return strlen($v) <= 500 && preg_match('#^https://#i', $v) === 1 && self::httpUrl($v) && preg_match('/[\s<>"\'`\\\\]/', $v) !== 1;
    }

    /**
     * 平台素材 lib:<id>（契约 product/50）。单独一种，故意不并进 image()：服务商主题包、AI 产出、custom_css 都用 image() 判断，
     * 那几处继续不认；只有站点配置校验器在确认库里真有这个 id 之后才放行。
     */
    public static function library(string $v): bool
    {
        return preg_match('/^lib:[a-z0-9][a-z0-9-]{1,62}$/D', trim($v)) === 1;
    }

    /** 站内路径：/xxx（不带 //、..、引号空白） */
    public static function sitePath(string $v): bool
    {
        return strlen($v) <= 500 && preg_match('#^/[A-Za-z0-9_\-/.%]*(\#[A-Za-z0-9_-]{1,64})?$#', $v) === 1 && ! str_starts_with($v, '//') && ! str_contains($v, '..');
    }

    public static function color(string $v): bool
    {
        return preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $v) === 1;
    }

    public static function check(string $format, string $v): bool
    {
        return match ($format) {
            'link' => self::link($v),
            // S2 区块用：站内路径 /xxx 也算
            'site-link' => self::link($v) || self::sitePath($v) || preg_match('/^asset:[1-9][0-9]{0,17}$/', $v) === 1,
            'media' => self::image($v) || self::sitePath($v)
                || preg_match('#^static:(themes|sections)/[a-z0-9][a-z0-9_-]{0,40}/[A-Za-z0-9_\-/]{1,160}\.(mp4|webm)$#', $v) === 1 && ! str_contains($v, '/.'),
            'image' => self::image($v),
            'color' => self::color($v),
            'icon' => preg_match('/^[a-z0-9-]{1,40}$/', $v) === 1,
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1,
            'email' => preg_match('/^[A-Za-z0-9._%+\-]{1,64}@[A-Za-z0-9.\-]{1,190}\.[A-Za-z]{2,24}$/', $v) === 1,
            'phone' => preg_match('/^[0-9+\-() ]{3,30}$/', $v) === 1,
            'page' => preg_match(self::PAGE_KEY, $v) === 1,
            default => true,   // richtext / textarea / 不认识的 format：只按字符串规则
        };
    }
}
