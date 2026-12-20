<?php

namespace App\Jdy2Rules;

use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay（第四波 Z2）：文本格式规则——内置格式（手机号、座机、邮箱、统一社会信用代码、身份证）与自定义正则。
 *
 * 自定义正则的防护（ReDoS）：
 *   1. 保存时：长度 ≤200、不许含控制字符；能编译；拿几条「最坏情况」探测串在回溯上限下试跑，超限就拒绝保存；
 *   2. 校验时：临时把 pcre.backtrack_limit / recursion_limit 调到很小，被校验文本超过 2000 字直接判不符合；
 *      preg_match 返回 false（超限）也判不符合并记 warning，不会把进程拖住。
 */
final class PatternChecks
{
    public const PRESETS = ['mobile', 'tel', 'email', 'uscc', 'id_card', 'custom'];

    public const PRESET_LABELS = [
        'mobile' => '手机号',
        'tel' => '座机号码',
        'email' => '邮箱',
        'uscc' => '统一社会信用代码',
        'id_card' => '身份证号',
        'custom' => '自定义格式',
    ];

    private const USCC_CHARS = '0123456789ABCDEFGHJKLMNPQRTUWXY';

    private const USCC_WEIGHTS = [1, 3, 9, 27, 19, 26, 16, 17, 20, 29, 25, 13, 8, 24, 10, 30, 28];

    private const ID_WEIGHTS = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];

    private const ID_CHECK = '10X98765432';

    /** 递归、子程序调用、回调：(?R) (?1) (?+1) (?&name) (?P>name) (?C) \g<1> \g'name' */
    private const SUBROUTINE_RE = '/\(\?(R|\d|[+-]\d|&|P>|C)|\\\\g[<\']/';

    /** 值是否符合格式（空值不在这里判，由调用方跳过） */
    public static function matches(string $preset, string $value, ?string $regex = null, bool $ignoreCase = false): bool
    {
        $v = trim(ValueTools::toHalfWidth($value));

        return match ($preset) {
            'mobile' => self::isMobile($v),
            'tel' => self::isTel($v),
            'email' => self::isEmail($v),
            'uscc' => self::isUscc($v),
            'id_card' => self::isIdCard($v),
            'custom' => $regex !== null && self::customMatches($regex, $value, $ignoreCase),
            default => true,
        };
    }

    public static function isMobile(string $v): bool
    {
        $v = preg_replace('/[\s-]/', '', $v) ?? $v;
        $v = preg_replace('/^(\+?86)/', '', $v) ?? $v;

        return preg_match('/^1[3-9]\d{9}$/', $v) === 1;
    }

    public static function isTel(string $v): bool
    {
        $v = preg_replace('/\s/', '', $v) ?? $v;
        if (preg_match('/^(400|800)-?\d{3}-?\d{4}$/', $v) === 1) {
            return true;
        }

        return preg_match('/^(\(0\d{2,3}\)|0\d{2,3}-?)?[2-9]\d{6,7}(-\d{1,6})?$/', $v) === 1;
    }

    public static function isEmail(string $v): bool
    {
        return strlen($v) <= 254 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** 统一社会信用代码（GB 32100-2015）：18 位，字符集不含 I O Z S V，第 18 位为校验码 */
    public static function isUscc(string $v): bool
    {
        $v = strtoupper($v);
        if (strlen($v) !== 18 || preg_match('/^[0-9A-HJ-NPQRTUWXY]{18}$/', $v) !== 1) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += strpos(self::USCC_CHARS, $v[$i]) * self::USCC_WEIGHTS[$i];
        }
        $check = 31 - ($sum % 31);
        if ($check === 31) {
            $check = 0;
        }

        return self::USCC_CHARS[$check] === $v[17];
    }

    /** 18 位居民身份证号：出生日期合法 + ISO 7064 MOD 11-2 校验位 */
    public static function isIdCard(string $v): bool
    {
        $v = strtoupper($v);
        if (preg_match('/^[1-9]\d{5}(\d{4})(\d{2})(\d{2})\d{3}[\dX]$/', $v, $m) !== 1) {
            return false;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($y < 1900 || ! checkdate($mo, $d, $y) || sprintf('%04d%02d%02d', $y, $mo, $d) > date('Ymd')) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += ((int) $v[$i]) * self::ID_WEIGHTS[$i];
        }

        return self::ID_CHECK[$sum % 11] === $v[17];
    }

    /**
     * 保存规则时检查自定义正则。返回 null = 可用；否则返回给用户看的原因。
     */
    public static function validateCustom(string $regex): ?string
    {
        $max = (int) config('jdy2_form_rules.regex_max_length', 200);
        if ($regex === '' || mb_strlen($regex, 'UTF-8') > $max) {
            return "自定义正则不能为空，且不超过 {$max} 个字符";
        }
        if (! mb_check_encoding($regex, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $regex) === 1) {
            return '自定义正则不能包含控制字符';
        }
        // 不允许回调、递归引用、内联改变匹配选项之外的特殊结构（它们是 ReDoS 和栈溢出的主要来源）
        if (preg_match(self::SUBROUTINE_RE, $regex) === 1) {
            return '自定义正则不支持递归 / 子程序调用';
        }
        $compiled = self::compile($regex, false);
        $ok = self::withLimits(static fn () => @preg_match($compiled, ''));
        if ($ok === false) {
            return '自定义正则写法不正确';
        }
        // 用几条「最坏情况」探测串在回溯上限下试跑，超限说明存在灾难性回溯
        foreach (self::probes() as $probe) {
            $r = self::withLimits(static fn () => @preg_match($compiled, $probe));
            if ($r === false) {
                return '自定义正则过于复杂（可能导致性能问题），请简化';
            }
        }

        return null;
    }

    public static function customMatches(string $regex, string $value, bool $ignoreCase = false): bool
    {
        if (mb_strlen($value, 'UTF-8') > (int) config('jdy2_form_rules.regex_subject_max_length', 2000)) {
            return false;
        }
        if (self::validateCustomCheap($regex) === false) {
            return false;
        }
        $compiled = self::compile($regex, $ignoreCase);
        $r = self::withLimits(static fn () => @preg_match($compiled, $value));
        if ($r === false) {
            Log::warning('jdy2.form_rules.regex_limit', ['error' => preg_last_error_msg(), 'len' => strlen($value)]);

            return false;
        }

        return $r === 1;
    }

    private static function validateCustomCheap(string $regex): bool
    {
        return $regex !== ''
            && mb_strlen($regex, 'UTF-8') <= (int) config('jdy2_form_rules.regex_max_length', 200)
            && preg_match('/[\x00-\x1F\x7F]/', $regex) !== 1
            && preg_match(self::SUBROUTINE_RE, $regex) !== 1;
    }

    /** 用户写的是不带定界符的正则；这里用 \x01 作定界符（用户正则里不可能出现控制字符，已在上面拒绝） */
    private static function compile(string $regex, bool $ignoreCase): string
    {
        return "\x01".$regex."\x01u".($ignoreCase ? 'i' : '');
    }

    /**
     * 在小的回溯 / 递归上限下执行，结束后恢复原值。
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private static function withLimits(callable $fn): mixed
    {
        $limit = (string) max(1000, (int) config('jdy2_form_rules.regex_backtrack_limit', 10000));
        $oldBt = ini_get('pcre.backtrack_limit');
        $oldRec = ini_get('pcre.recursion_limit');
        ini_set('pcre.backtrack_limit', $limit);
        ini_set('pcre.recursion_limit', $limit);
        try {
            return $fn();
        } finally {
            ini_set('pcre.backtrack_limit', (string) $oldBt);
            ini_set('pcre.recursion_limit', (string) $oldRec);
        }
    }

    /** @return list<string> */
    private static function probes(): array
    {
        $out = [];
        foreach (['a', '1', ' ', 'aA', 'ab', '0.', '@a', '中'] as $unit) {
            $out[] = str_repeat($unit, 40).'!';
            $out[] = str_repeat($unit, 40)."\u{FFFF}";
        }

        return $out;
    }
}
