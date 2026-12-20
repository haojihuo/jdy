<?php

namespace App\Jdy2Io;

/**
 * jdy2 overlay（第四波 Z1）：把表格里的一个单元格（文字 / 数字）按字段类型转成要存的值（契约 Z1 第 4 条，转换在服务端做）。
 *
 *   数字：去千分位、货币符号、全角；「50%」→ 0.5；最多 15 位有效数字
 *   日期：Excel 日期序列号、2026-01-31 / 2026/1/31 / 2026.1.31 / 2026年1月31日 / 20260131，可带时分秒；按字段格式存
 *   日期范围：「开始 ~ 结束」（~ ～ 至 到，或两边带空格的 -）
 *   单选 / 下拉：按选项文字（其次选项值）匹配；多选按「、 , ， ; ；」或换行分隔
 *   成员 / 部门：按姓名 / 部门名（见 OrgDirectory）；选择数据：见 SelectDataMatcher
 *
 * convert() 返回 [值, 错误, 是否为空]；空单元格 = [null, null, true]。
 */
final class ValueConverter
{
    private const SPLIT = '/\s*(?:[、,，;；]|\r?\n)\s*/u';

    public function __construct(
        private readonly ?OrgDirectory $org,
        private readonly ?SelectDataMatcher $selectData,
        private readonly int $maxCellChars = 5000,
    ) {}

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    public function convert(array $field, mixed $raw): array
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return [null, null, true];
        }
        if (! is_scalar($raw)) {
            return [null, '值的格式不对', false];
        }
        $type = (string) ($field['type'] ?? '');
        $text = self::text($raw);
        if (mb_strlen($text) > $this->maxCellChars) {
            return [null, '内容太长（最多 '.$this->maxCellChars.' 个字）', false];
        }

        return match ($type) {
            'input_text', 'textarea' => [str_replace("\0", '', $text), null, false],
            'number' => $this->number($field, $raw),
            'date_time' => $this->date($field, $raw),
            'date_range' => $this->dateRange($field, $text),
            'radio', 'select' => $this->option($field, $text),
            'checkbox', 'multi_select' => $this->options($field, $text),
            'member_picker', 'department_picker' => $this->org($type, $text),
            'member_multi', 'department_multi' => $this->orgMulti($type, $text),
            'select_data' => $this->selectData === null ? [null, '暂不支持', false] : $this->selectData->match($field, $text),
            default => [null, '这种字段不支持导入', false],
        };
    }

    /** 单元格转文字：整数值的浮点数不带「.0」 */
    public static function text(mixed $raw): string
    {
        if (is_bool($raw)) {
            return $raw ? '是' : '否';
        }
        if (is_float($raw)) {
            if (is_finite($raw) && floor($raw) === $raw && abs($raw) < 1e15) {
                return (string) (int) $raw;
            }

            return rtrim(rtrim(sprintf('%.12F', $raw), '0'), '.');
        }

        return trim((string) $raw);
    }

    public static function halfWidth(string $s): string
    {
        return strtr($s, [
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
            '．' => '.', '－' => '-', '＋' => '+', '％' => '%', '，' => ',', '：' => ':', '／' => '/', '　' => ' ',
        ]);
    }

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    private function number(array $field, mixed $raw): array
    {
        if (is_int($raw) || is_float($raw)) {
            if (! is_finite((float) $raw)) {
                return [null, '必须是数字', false];
            }

            return $this->digitsOk((string) $raw) ? [$raw, null, false] : [null, '数字位数太多（最多 15 位有效数字）', false];
        }
        $s = self::halfWidth(trim((string) $raw));
        $s = str_replace([',', ' ', '¥', '￥', '$', '元'], '', $s);
        $percent = str_ends_with($s, '%');
        if ($percent) {
            $s = substr($s, 0, -1);
        }
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $s) !== 1) {
            return [null, '「'.self::text($raw).'」不是数字', false];
        }
        if (! $this->digitsOk($s)) {
            return [null, '数字位数太多（最多 15 位有效数字）', false];
        }
        if ($percent) {
            return [round(((float) $s) / 100, 12), null, false];
        }
        if (preg_match('/^[+-]?\d+$/', $s) === 1 && strlen(ltrim($s, '+-')) <= 15) {
            return [(int) $s, null, false];
        }

        return [(float) $s, null, false];
    }

    private function digitsOk(string $s): bool
    {
        $s = strtolower(ltrim($s, '+-'));
        if (str_contains($s, 'e')) {
            $s = explode('e', $s)[0];
        }
        $digits = rtrim(ltrim(str_replace('.', '', $s), '0'), '0');

        return strlen($digits) <= 15;
    }

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    private function date(array $field, mixed $raw): array
    {
        $ts = self::parseDate($raw);
        if ($ts === null) {
            return [null, '「'.self::text($raw).'」不是有效日期，请写成 2026-01-31 这样', false];
        }

        return [self::formatDate($ts, FieldCatalog::dateFormat($field)), null, false];
    }

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    private function dateRange(array $field, string $text): array
    {
        $parts = preg_split('/\s*(?:~|～|至|到)\s*|\s+-\s+/u', trim($text)) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));
        if (count($parts) !== 2) {
            return [null, '日期范围请写成「2026-01-01 ~ 2026-01-31」', false];
        }
        $a = self::parseDate($parts[0]);
        $b = self::parseDate($parts[1]);
        if ($a === null || $b === null) {
            return [null, '日期范围里有无效日期', false];
        }
        if ($a > $b) {
            return [null, '日期范围的开始晚于结束', false];
        }
        $fmt = FieldCatalog::dateFormat($field);

        return [[self::formatDate($a, $fmt), self::formatDate($b, $fmt)], null, false];
    }

    /** 解析成 UTC 时间戳（按「墙上时间」处理，不做时区换算）；不认识返回 null */
    public static function parseDate(mixed $raw): ?int
    {
        if (is_int($raw) || is_float($raw) || (is_string($raw) && preg_match('/^\d+(\.\d+)?$/', trim($raw)) === 1)) {
            $n = (float) $raw;
            $str = trim((string) $raw);
            if (preg_match('/^\d{8}$/', $str) === 1) {
                return self::ymd((int) substr($str, 0, 4), (int) substr($str, 4, 2), (int) substr($str, 6, 2), 0, 0, 0);
            }
            if ($n >= 1 && $n < 2958466) {
                // Excel 1900 日期系统：1899-12-30 为第 0 天（Excel 把 1900-02-29 也算进去了，60 之前差一天，这里按常见做法忽略）
                $seconds = (int) round($n * 86400);

                return gmmktime(0, 0, 0, 12, 30, 1899) + $seconds;
            }

            return null;
        }
        if (! is_string($raw)) {
            return null;
        }
        $s = self::halfWidth(trim($raw));
        $s = str_replace(['年', '月', '/', '.'], '-', $s);
        $s = str_replace(['日', '号'], '', $s);
        $s = str_replace(['时', '点'], ':', $s);
        $s = str_replace(['分', '秒'], [':', ''], $s);
        $s = preg_replace('/\s+|T/', ' ', $s) ?? $s;
        $s = rtrim(trim($s), ':');
        if (preg_match('/^(\d{4})-(\d{1,2})(?:-(\d{1,2}))?(?: (\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/', $s, $m) !== 1) {
            return null;
        }

        $day = ($m[3] ?? '') === '' ? 1 : (int) $m[3];

        return self::ymd((int) $m[1], (int) $m[2], $day, (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
    }

    private static function ymd(int $y, int $mo, int $d, int $h, int $i, int $s): ?int
    {
        if ($y < 1000 || $y > 9999 || ! checkdate($mo, $d, $y) || $h > 23 || $i > 59 || $s > 59) {
            return null;
        }

        return gmmktime($h, $i, $s, $mo, $d, $y);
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

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    private function option(array $field, string $text): array
    {
        $hit = self::matchOption($field, $text);

        return $hit !== null ? [$hit, null, false] : [null, self::optionError($field, $text), false];
    }

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    private function options(array $field, string $text): array
    {
        $out = [];
        foreach (preg_split(self::SPLIT, trim($text)) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            $hit = self::matchOption($field, $part);
            if ($hit === null) {
                return [null, self::optionError($field, $part), false];
            }
            if (! in_array($hit, $out, true)) {
                $out[] = $hit;
            }
        }

        return $out === [] ? [null, null, true] : [$out, null, false];
    }

    public static function matchOption(array $field, string $text): ?string
    {
        $text = trim($text);
        $opts = FieldCatalog::options($field);
        foreach ($opts as $o) {
            if ($o['label'] === $text) {
                return $o['value'];
            }
        }
        foreach ($opts as $o) {
            if ($o['value'] === $text) {
                return $o['value'];
            }
        }
        $lower = mb_strtolower($text);
        foreach ($opts as $o) {
            if (mb_strtolower($o['label']) === $lower) {
                return $o['value'];
            }
        }

        return null;
    }

    private static function optionError(array $field, string $text): string
    {
        $labels = FieldCatalog::optionLabels($field);
        $show = implode('、', array_slice($labels, 0, 10)).(count($labels) > 10 ? '…' : '');

        return '「'.trim($text).'」不是可选项'.($show !== '' ? '（可选：'.$show.'）' : '');
    }

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    private function org(string $type, string $text): array
    {
        if ($this->org === null) {
            return [null, '暂不支持', false];
        }
        [$v, $err] = str_starts_with($type, 'member') ? $this->org->member($text) : $this->org->department($text);

        return [$v, $err, false];
    }

    /** @return array{0: mixed, 1: ?string, 2: bool} */
    private function orgMulti(string $type, string $text): array
    {
        $out = [];
        $seen = [];
        foreach (preg_split(self::SPLIT, trim($text)) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            [$v, $err] = $this->org($type === 'member_multi' ? 'member_picker' : 'department_picker', $part);
            if ($err !== null) {
                return [null, $err, false];
            }
            if (! isset($seen[$v['id']])) {
                $seen[$v['id']] = true;
                $out[] = $v;
            }
        }

        return $out === [] ? [null, null, true] : [$out, null, false];
    }
}
