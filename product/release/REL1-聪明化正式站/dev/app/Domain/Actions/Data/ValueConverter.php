<?php

namespace App\Domain\Actions\Data;

/**
 * 把用户说的值按字段类型转成要存的值；不合规就说清楚哪里不对。
 *
 * 规则照 overlay/newcube/services/forms-service/app/Jdy2Io/ValueConverter.php（表格导入），只去掉了 Excel 日期序列号，
 * 加上了单行文本的长度、选择数据走接口查。表单服务自己不校验选项和必填，所以这里必须校验全。
 */
final class ValueConverter
{
    private const SPLIT = '/\s*(?:[、,，;；]|\r?\n)\s*/u';

    private const MAX_CHARS = 5000;

    public function __construct(private readonly OrgLookup $org, private readonly RelatedRecords $related) {}

    /** @return array{0: mixed, 1: ?string} [存储值, 错误]；空白 = [null, null] */
    public function convert(array $field, mixed $raw): array
    {
        if (is_array($raw)) {
            $raw = implode('、', array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $raw));
        }
        if (is_bool($raw)) {
            $raw = $raw ? '是' : '否';
        }
        if ($raw === null || ! is_scalar($raw) || trim((string) $raw) === '') {
            return [null, null];
        }
        $text = str_replace("\0", '', trim((string) $raw));
        if (mb_strlen($text) > self::MAX_CHARS) {
            return [null, '内容太长，最多 '.self::MAX_CHARS.' 个字'];
        }
        $type = (string) ($field['type'] ?? '');

        return match ($type) {
            'input_text' => ($max = FormSchema::textMaxLength($field)) !== null && mb_strlen($text) > $max ? [null, "最多 {$max} 个字，现在有 ".mb_strlen($text).' 个字'] : [$text, null],
            'textarea' => [$text, null],
            'number' => self::number($text),
            'date_time' => $this->date($field, $text),
            'date_range' => $this->dateRange($field, $text),
            'radio', 'select' => $this->option($field, $text),
            'checkbox', 'multi_select' => $this->many($text, fn (string $p): array => $this->option($field, $p)),
            'member_picker' => $this->org->member($text),
            'department_picker' => $this->org->department($text),
            'member_multi' => $this->many($text, fn (string $p): array => $this->org->member($p)),
            'department_multi' => $this->many($text, fn (string $p): array => $this->org->department($p)),
            'select_data' => $this->related->match($field, $text),
            default => [null, '不支持在对话里填写'],
        };
    }

    /** @return array{0: int|float|null, 1: ?string} */
    public static function number(string $text): array
    {
        $s = str_replace([',', ' ', '¥', '￥', '$', '元'], '', self::halfWidth($text));
        $unit = 1;
        if (str_ends_with($s, '万')) {
            $unit = 10000;
            $s = mb_substr($s, 0, -1);
        }
        $percent = str_ends_with($s, '%');
        if ($percent) {
            $s = substr($s, 0, -1);
        }
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $s) !== 1) {
            return [null, "「{$text}」不是数字"];
        }
        if (strlen(rtrim(ltrim(str_replace('.', '', ltrim($s, '+-')), '0'), '0')) > 15) {
            return [null, '数字位数太多，最多 15 位'];
        }
        $n = $percent ? round(((float) $s) / 100, 12) : ((float) $s) * $unit;

        return [floor($n) === $n && abs($n) < 1e15 ? (int) $n : $n, null];
    }

    /** 解析成时间戳（按字面时间，不换算时区）；不认识返回 null */
    public static function parseDate(string $raw): ?int
    {
        $s = self::halfWidth(trim($raw));
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $s, $m) === 1) {
            return self::ymd((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0);
        }
        $s = str_replace(['年', '月', '/', '.'], '-', $s);
        $s = str_replace(['日', '号'], '', $s);
        $s = str_replace(['时', '点'], ':', $s);
        $s = str_replace(['分', '秒'], [':', ''], $s);
        $s = rtrim(trim(preg_replace('/\s+|T/', ' ', $s) ?? $s), ':-');
        if (preg_match('/^(\d{4})-(\d{1,2})(?:-(\d{1,2}))?(?: (\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/', $s, $m) !== 1) {
            return null;
        }

        return self::ymd((int) $m[1], (int) $m[2], ($m[3] ?? '') === '' ? 1 : (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
    }

    public static function formatDate(int $ts, string $format): string
    {
        return gmdate(match ($format) {
            'YYYY-MM' => 'Y-m',
            'YYYY-MM-DD HH:mm' => 'Y-m-d H:i',
            'YYYY-MM-DD HH:mm:ss' => 'Y-m-d H:i:s',
            default => 'Y-m-d',
        }, $ts);
    }

    /** @param list<array{label: string, value: string}> $options */
    public static function matchOption(array $options, string $text): ?string
    {
        $text = trim($text);
        foreach (['label', 'value'] as $k) {
            foreach ($options as $o) {
                if ($o[$k] === $text) {
                    return $o['value'];
                }
            }
        }
        foreach ($options as $o) {
            if (mb_strtolower($o['label']) === mb_strtolower($text)) {
                return $o['value'];
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function option(array $field, string $text): array
    {
        $options = FormSchema::options($field);
        $hit = self::matchOption($options, $text);
        if ($hit !== null) {
            return [$hit, null];
        }
        $labels = array_column($options, 'label');

        return [null, "没有「{$text}」这个选项".($labels === [] ? '' : '，可选：'.implode('、', array_slice($labels, 0, 15)).(count($labels) > 15 ? ' 等' : ''))];
    }

    /**
     * @param  callable(string): array{0: mixed, 1: ?string}  $one
     * @return array{0: ?list<mixed>, 1: ?string}
     */
    private function many(string $text, callable $one): array
    {
        $out = [];
        foreach (preg_split(self::SPLIT, $text) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            [$v, $err] = $one(trim($part));
            if ($err !== null) {
                return [null, $err];
            }
            if (! in_array($v, $out, true)) {
                $out[] = $v;
            }
        }

        return [$out === [] ? null : $out, null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function date(array $field, string $text): array
    {
        $ts = self::parseDate($text);

        return $ts === null ? [null, "「{$text}」不是有效的日期，请写成 2026-01-31 这样"] : [self::formatDate($ts, FormSchema::dateFormat($field)), null];
    }

    /** @return array{0: ?list<string>, 1: ?string} */
    private function dateRange(array $field, string $text): array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*(?:~|～|至|到|、)\s*|\s+-\s+/u', $text) ?: []), static fn (string $p): bool => $p !== ''));
        $a = count($parts) === 2 ? self::parseDate($parts[0]) : null;
        $b = count($parts) === 2 ? self::parseDate($parts[1]) : null;
        if ($a === null || $b === null) {
            return [null, '请写清开始和结束日期，比如「2026-01-01 至 2026-01-31」'];
        }
        if ($a > $b) {
            return [null, '开始日期晚于结束日期'];
        }
        $fmt = FormSchema::dateFormat($field);

        return [[self::formatDate($a, $fmt), self::formatDate($b, $fmt)], null];
    }

    private static function ymd(int $y, int $mo, int $d, int $h, int $i, int $s): ?int
    {
        if ($y < 1000 || $y > 9999 || ! checkdate($mo, $d, $y) || $h > 23 || $i > 59 || $s > 59) {
            return null;
        }

        return gmmktime($h, $i, $s, $mo, $d, $y);
    }

    private static function halfWidth(string $s): string
    {
        return strtr($s, [
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
            '．' => '.', '－' => '-', '＋' => '+', '％' => '%', '，' => ',', '：' => ':', '／' => '/', '　' => ' ',
        ]);
    }
}
