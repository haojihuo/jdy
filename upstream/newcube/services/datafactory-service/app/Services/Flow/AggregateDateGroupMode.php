<?php

namespace App\Services\Flow;

/**
 * 分组节点：日期/时间字段按粒度截断（与前端 aggregateDateGroupMode.ts 对齐）。
 */
final class AggregateDateGroupMode
{
    /** @var list<string> */
    public const MODES = [
        '年',
        '年-月',
        '年-月-日',
        '年-月-日 时',
        '年-月-日 时:分',
        '年-月-日 时:分:秒',
    ];

    public static function isDateTimeFieldType(string $fieldType): bool
    {
        $t = strtolower(trim($fieldType));

        return str_contains($t, 'date') || str_contains($t, 'time');
    }

    public static function normalizeMode(mixed $raw, string $fieldType = 'string'): ?string
    {
        $m = trim((string) $raw);
        if ($m !== '' && in_array($m, self::MODES, true)) {
            return $m;
        }
        if (self::isDateTimeFieldType($fieldType)) {
            return self::defaultMode($fieldType);
        }

        return null;
    }

    public static function defaultMode(string $fieldType): string
    {
        $t = strtolower(trim($fieldType));
        if ($t === 'date' || (str_contains($t, 'date') && ! str_contains($t, 'time'))) {
            return '年-月-日';
        }

        return '年-月-日 时:分';
    }

    /**
     * @return string|null 格式化后的分组键；无法解析时返回 null
     */
    public static function formatValue(mixed $value, string $mode): ?string
    {
        $s = self::toNormalizedString($value);
        if ($s === null) {
            return null;
        }

        return match ($mode) {
            '年' => substr($s, 0, 4),
            '年-月' => strlen($s) >= 7 ? substr($s, 0, 7) : substr($s, 0, 4),
            '年-月-日' => strlen($s) >= 10 ? substr($s, 0, 10) : substr($s, 0, min(10, strlen($s))),
            '年-月-日 时' => strlen($s) >= 13 ? substr($s, 0, 13) : substr($s, 0, min(13, strlen($s))),
            '年-月-日 时:分' => strlen($s) >= 16 ? substr($s, 0, 16) : substr($s, 0, min(16, strlen($s))),
            '年-月-日 时:分:秒' => strlen($s) >= 19 ? substr($s, 0, 19) : substr($s, 0, min(19, strlen($s))),
            default => $s,
        };
    }

    /** MySQL DATE_FORMAT 模板 */
    public static function mysqlFormat(string $mode): string
    {
        return match ($mode) {
            '年' => '%Y',
            '年-月' => '%Y-%m',
            '年-月-日' => '%Y-%m-%d',
            '年-月-日 时' => '%Y-%m-%d %H',
            '年-月-日 时:分' => '%Y-%m-%d %H:%i',
            '年-月-日 时:分:秒' => '%Y-%m-%d %H:%i:%s',
            default => '%Y-%m-%d',
        };
    }

    public static function sqlGroupExpression(string $quotedField, string $mode): string
    {
        $fmt = self::mysqlFormat($mode);

        return 'DATE_FORMAT('.$quotedField.", '".$fmt."')";
    }

    private static function toNormalizedString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_int($value) || is_float($value)) {
            $ts = (int) $value;
            if ($ts > 1_000_000_000_000) {
                $ts = (int) floor($ts / 1000);
            }

            return date('Y-m-d H:i:s', $ts);
        }
        $s = trim((string) $value);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d{10,13}$/', $s)) {
            $ts = (int) $s;
            if (strlen($s) >= 13) {
                $ts = (int) floor($ts / 1000);
            }

            return date('Y-m-d H:i:s', $ts);
        }
        $s = str_replace('T', ' ', $s);
        $s = preg_replace('/\.\d+Z?$/i', '', $s) ?? $s;

        return trim($s);
    }
}
