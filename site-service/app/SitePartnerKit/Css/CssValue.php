<?php

namespace App\SitePartnerKit\Css;

/**
 * CSS 值过滤（Q2-包格式 §5.3）：
 *   safe()  模板 style 属性里的**变量**值（客户填的参数）：只放行颜色和「数字 + 单位」，其余输出空。
 *   token() 主题 manifest.tokens 的值：再加 var(--x)、rgb/hsl()、字体栈、关键字，以及它们空格分隔的组合（阴影等）。
 */
final class CssValue
{
    private const COLOR = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/';

    private const NUMBER = '/^-?(?:\d{1,6}(?:\.\d{1,4})?|\.\d{1,4})(?:px|%|em|rem|vh|vw|s|ms|deg|fr)?$/';

    public static function safe(string $v): bool
    {
        $v = trim($v);

        return $v !== '' && (preg_match(self::COLOR, $v) === 1 || preg_match(self::NUMBER, $v) === 1);
    }

    public static function token(string $v): bool
    {
        $v = trim($v);
        if ($v === '' || strlen($v) > 200 || preg_match('/[\x00-\x1F\x7F;{}<>\\\\@]/', $v) === 1) {
            return false;
        }
        if (preg_match('/(?:url|expression|javascript|vbscript|attr|image-set|env|element|paint)\s*\(|javascript:|expression/i', $v) === 1) {
            return false;
        }
        // 字体栈：「"Noto Sans SC", "PingFang SC", sans-serif」
        if (preg_match('/^[A-Za-z0-9 ,"\'\-\x{3400}-\x{9fff}]{1,120}$/u', $v) === 1 && substr_count($v, '"') % 2 === 0 && substr_count($v, "'") % 2 === 0) {
            return true;
        }
        $parts = preg_split('/\s+(?![^(]*\))/', $v) ?: [];
        if (count($parts) > 8) {
            return false;
        }
        foreach ($parts as $p) {
            if (! self::atom($p)) {
                return false;
            }
        }

        return true;
    }

    private static function atom(string $p): bool
    {
        return preg_match(self::COLOR, $p) === 1
            || preg_match(self::NUMBER, $p) === 1
            || preg_match('/^var\(--[a-z][a-z0-9-]{0,30}\)$/', $p) === 1
            || preg_match('/^(?:rgb|rgba|hsl|hsla)\(\s*[0-9.%]+(?:\s*[,\/ ]\s*[0-9.%]+){2,3}\s*\)$/', $p) === 1
            || preg_match('/^[a-z][a-z-]{0,29}$/', $p) === 1;
    }
}
