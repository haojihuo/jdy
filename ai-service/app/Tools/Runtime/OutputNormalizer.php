<?php

namespace App\Tools\Runtime;

use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;

/**
 * 把模型 / OCR 的原始输出收口成能直接写回表单字段的值。
 * 收不进去的（枚举对不上、数字解析不出）→ null + warning，绝不写脏值。
 */
class OutputNormalizer
{
    public function __construct(private readonly OutputSchema $schema) {}

    /**
     * @param  array<string, mixed>  $raw  模型给的 outputs
     * @param  array<string, mixed>  $confidence  模型给的 confidence
     * @return array{outputs: array<string, mixed>, confidence: array<string, float|null>, warnings: list<string>}
     */
    public function normalize(ToolDefinition $def, array $raw, array $confidence = []): array
    {
        $outputs = [];
        $conf = [];
        $warnings = [];

        foreach ($def->outputs as $p) {
            $v = $raw[$p->key] ?? null;
            $w = [];
            $value = $this->one($p, $v, $w);
            $outputs[$p->key] = $value;
            $c = $confidence[$p->key] ?? null;
            // 没给把握度的：总开关开着时留空（显示「请核对」），关着照旧算 0.85
            $conf[$p->key] = match (true) {
                $value === null => ResultChecks::on() && $c === null ? null : 0.0,
                is_numeric($c) => max(0.0, min(1.0, (float) $c)),
                default => ResultChecks::on() ? null : 0.85,
            };
            foreach ($w as $msg) {
                $warnings[] = "「{$p->label}」{$msg}";
            }
        }

        return ['outputs' => $outputs, 'confidence' => $conf, 'warnings' => $warnings];
    }

    /** @param  list<string>  $warnings */
    public function one(ParamSpec $p, mixed $v, array &$warnings, int $depth = 0): mixed
    {
        if ($v === null || (is_string($v) && trim($v) === '') || (is_array($v) && $v === [] && ! in_array($p->type, ['multi_enum', 'table'], true))) {
            return null;
        }
        if (is_string($v) && in_array(trim(mb_strtolower($v)), ['null', 'none', '无', '未知', 'n/a', '-', '—', '/'], true)) {
            return null;
        }

        switch ($p->type) {
            case 'number':
                return $this->number($v, $warnings);
            case 'boolean':
                if (is_bool($v)) {
                    return $v;
                }
                $s = mb_strtolower(trim((string) (is_scalar($v) ? $v : '')));
                if (in_array($s, ['true', '1', 'yes', 'y', '是', '合格', '有', '对'], true)) {
                    return true;
                }
                if (in_array($s, ['false', '0', 'no', 'n', '否', '不合格', '无', '错'], true)) {
                    return false;
                }
                $warnings[] = "无法判断是 / 否：{$s}";

                return null;
            case 'date':
                return $this->date($v, false, $warnings);
            case 'datetime':
                return $this->date($v, true, $warnings);
            case 'enum':
                $s = is_array($v) ? (string) ($v[0] ?? '') : trim((string) $v);
                if ($p->enum === []) {
                    return $s;
                }
                if (in_array($s, $p->enum, true)) {
                    return $s;
                }
                $m = $this->schema->closest($s, $p->enum);
                if ($m === null) {
                    $warnings[] = "「{$s}」不在选项内，已留空";

                    return null;
                }

                return $m;
            case 'multi_enum':
                $items = is_array($v) ? $v : preg_split('/[,，、;；\n]+/u', (string) $v);
                $out = [];
                foreach ((array) $items as $it) {
                    $s = trim((string) (is_array($it) ? ($it['label'] ?? $it['value'] ?? '') : $it));
                    if ($s === '') {
                        continue;
                    }
                    if ($p->enum === [] || in_array($s, $p->enum, true)) {
                        $out[] = $s;

                        continue;
                    }
                    $m = $this->schema->closest($s, $p->enum);
                    if ($m === null) {
                        $warnings[] = "「{$s}」不在选项内，已忽略";
                    } else {
                        $out[] = $m;
                    }
                }

                return array_values(array_unique($out));
            case 'table':
                if (! is_array($v)) {
                    $warnings[] = '返回的不是表格，已留空';

                    return [];
                }
                $rows = [];
                foreach ($v as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $r = [];
                    foreach ($p->item as $col) {
                        $cw = [];
                        $r[$col->key] = $this->one($col, $row[$col->key] ?? $row[$col->label] ?? null, $cw, $depth + 1);
                    }
                    // 整行全空就丢
                    if (array_filter($r, static fn ($x): bool => $x !== null && $x !== [] && $x !== '') !== []) {
                        $rows[] = $r;
                    }
                }

                return $rows;
            case 'long_text':
                return is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            case 'member':
            case 'department':
                // P0：成员 / 部门以文字返回，前端按名字匹配；匹配不到由用户选
                return is_array($v) ? implode('、', array_map(static fn ($x): string => is_array($x) ? (string) ($x['name'] ?? '') : (string) $x, $v)) : trim((string) $v);
            default:
                if (is_array($v)) {
                    return implode('、', array_map(static fn ($x): string => is_scalar($x) ? (string) $x : json_encode($x, JSON_UNESCAPED_UNICODE), $v));
                }
                $s = trim((string) $v);

                return mb_strlen($s) > 2000 ? mb_substr($s, 0, 2000) : $s;
        }
    }

    /** @param  list<string>  $warnings */
    private function number(mixed $v, array &$warnings): ?float
    {
        if (is_int($v) || is_float($v)) {
            return $v + 0;
        }
        $s = trim((string) (is_scalar($v) ? $v : ''));
        $s = str_replace(['，', ',', ' ', '　'], '', $s);
        // 全角数字
        $s = mb_convert_kana($s, 'a') ?: $s;
        // 中文「万 / 亿」
        $mult = 1;
        if (preg_match('/^(-?[\d.]+)\s*万/u', $s, $m) === 1) {
            $s = $m[1];
            $mult = 10000;
        } elseif (preg_match('/^(-?[\d.]+)\s*亿/u', $s, $m) === 1) {
            $s = $m[1];
            $mult = 100000000;
        }
        if (preg_match('/-?\d+(\.\d+)?/', $s, $m) !== 1) {
            $warnings[] = "无法解析为数字：{$s}";

            return null;
        }
        $n = (float) $m[0] * $mult;
        if (str_contains($s, '%') && $mult === 1) {
            // 百分比保留原数值（字段通常是「%」为单位的数字），不换算
        }

        return $n == (int) $n && abs($n) < PHP_INT_MAX ? (float) (int) $n : $n;
    }

    /** @param  list<string>  $warnings */
    private function date(mixed $v, bool $withTime, array &$warnings): ?string
    {
        $s = trim((string) (is_scalar($v) ? $v : ''));
        if ($s === '') {
            return null;
        }
        $s = mb_convert_kana($s, 'a') ?: $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        // 中文年月日 / 点分 / 斜杠 → 横杠
        $s = preg_replace('/(\d{4})\s*[年.\/]\s*(\d{1,2})\s*[月.\/]\s*(\d{1,2})(?:\s*日)?/u', '$1-$2-$3', $s) ?? $s;
        $s = preg_replace('/(\d{4})\s*年\s*(\d{1,2})\s*月/u', '$1-$2-01', $s) ?? $s;
        $s = str_replace(['时', '分', '点'], [':', ':', ':'], $s);
        $s = preg_replace('/:\s*(?=\s|$)/', '', $s) ?? $s;
        // 纯 8 位数字
        if (preg_match('/^\d{8}$/', $s) === 1) {
            $s = substr($s, 0, 4).'-'.substr($s, 4, 2).'-'.substr($s, 6, 2);
        }
        if (in_array(mb_strtolower($s), ['长期', '永久', 'permanent', 'long-term'], true)) {
            return null;
        }

        try {
            $dt = new \DateTimeImmutable($s);
        } catch (\Throwable) {
            $warnings[] = "无法解析为日期：{$s}";

            return null;
        }
        $y = (int) $dt->format('Y');
        if ($y < 1900 || $y > 2100) {
            $warnings[] = "日期超出合理范围：{$s}";

            return null;
        }

        return $withTime ? $dt->format('Y-m-d H:i:s') : $dt->format('Y-m-d');
    }

    /**
     * 从模型文本里宽松地抠出 JSON（视觉模型不支持 json 模式时会裹 ``` 或加一句话）。
     *
     * @return array<string, mixed>|null
     */
    public static function extractJson(string $content): ?array
    {
        $c = trim($content);
        $decoded = json_decode($c, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/su', $c, $m) === 1) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        $start = strpos($c, '{');
        $end = strrpos($c, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $slice = substr($c, $start, $end - $start + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            // 模型把换行 / 制表符直接写进了字符串（多行整改措施最常见）：转义后再试一次
            $slice = self::escapeControlCharsInStrings($slice);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            // 少写了收尾的「}」（outputs 没闭合就接着写 confidence 的情况）：补齐再试一次
            $decoded = json_decode(self::closeUnbalancedBraces($slice), true);
            if (is_array($decoded)) {
                return self::hoistMisnested($decoded);
            }
        }

        return null;
    }

    /**
     * 模型偶尔把 confidence / evidence / notes 写进 outputs 里（通常伴随少一个「}」）。
     * 这些键不是出参时提到顶层，避免被当成多余出参丢掉。
     *
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    private static function hoistMisnested(array $decoded): array
    {
        $outputs = $decoded['outputs'] ?? null;
        if (! is_array($outputs)) {
            return $decoded;
        }
        foreach (['confidence', 'evidence', 'notes'] as $k) {
            if (array_key_exists($k, $outputs) && ! array_key_exists($k, $decoded)) {
                $decoded[$k] = $outputs[$k];
                unset($outputs[$k]);
            }
        }
        $decoded['outputs'] = $outputs;

        return $decoded;
    }

    /** 数一下字符串字面量之外的 { } 是否配平，少的补在末尾 */
    private static function closeUnbalancedBraces(string $json): string
    {
        $structural = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/su', '""', $json) ?? $json;
        $missing = substr_count($structural, '{') - substr_count($structural, '}');
        if ($missing <= 0 || $missing > 8) {
            return $json;
        }
        return rtrim($json).str_repeat('}', $missing);
    }

    /** 只处理双引号字符串字面量内部的裸控制字符，不碰结构部分 */
    private static function escapeControlCharsInStrings(string $json): string
    {
        $out = preg_replace_callback(
            '/"(?:[^"\\\\]|\\\\.)*"/su',
            static fn (array $m): string => str_replace(["\r\n", "\r", "\n", "\t"], ['\\n', '\\n', '\\n', '\\t'], $m[0]),
            $json,
        );

        return is_string($out) ? $out : $json;
    }
}
