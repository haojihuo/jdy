<?php

namespace App\Tools\Runtime;

use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;

/**
 * 出参 → 给模型看的 JSON 结构说明 + 对模型返回的结构性检查（缺键 / 类型 / 枚举越界）。
 *
 * 模型统一返回 {"outputs": {...}, "confidence": {...}, "notes": "..."}：
 *  - outputs    每个出参一个键，认不出 → null（不要编）
 *  - confidence 每个出参 0~1 的把握
 *  - notes      一句话说明看不清 / 有歧义的地方
 */
class OutputSchema
{
    public function describe(ToolDefinition $def): string
    {
        $lines = ['{', '  "outputs": {'];
        $n = count($def->outputs);
        foreach ($def->outputs as $i => $p) {
            $lines[] = '    "'.$p->key.'": '.$this->typeHint($p).($i < $n - 1 ? ',' : '').'    // '.$p->label.($p->description !== '' ? '：'.$p->description : '');
        }
        $lines[] = '  },';
        $lines[] = '  "confidence": { "<出参键>": 0~1 的小数 },';
        $lines[] = '  "evidence": { "<出参键>": "这个值的依据：图上 / 文中原样摘录的片段（40 字内），或所引用参考资料的名称；没有依据就不要写这个键" },';
        $lines[] = '  "notes": "看不清 / 有歧义时一句话说明，否则空字符串"';
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /**
     * 模型给的 evidence 收口：只留已定义且有值的出参、字符串、截 120 字。
     *
     * @param  array<string, mixed>  $outputs  已收口的出参
     * @return array<string, string>
     */
    public function evidence(ToolDefinition $def, mixed $raw, array $outputs): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($def->outputs as $p) {
            $e = $raw[$p->key] ?? null;
            if (! is_scalar($e) || ($outputs[$p->key] ?? null) === null) {
                continue;
            }
            $s = trim((string) $e);
            if ($s === '') {
                continue;
            }
            $out[$p->key] = mb_strlen($s) > 120 ? mb_substr($s, 0, 120).'…' : $s;
        }

        return $out;
    }

    /** JSON Schema（给支持 json_schema 的模型 / 前端展示） */
    public function jsonSchema(ToolDefinition $def): array
    {
        $props = [];
        foreach ($def->outputs as $p) {
            $props[$p->key] = $this->schemaOf($p);
        }

        return [
            'type' => 'object',
            'properties' => [
                'outputs' => ['type' => 'object', 'properties' => $props],
                'confidence' => ['type' => 'object', 'additionalProperties' => ['type' => 'number']],
                'evidence' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['outputs'],
        ];
    }

    /**
     * 结构性违规（回灌修正用）。只查「模型能改」的问题：缺键、明显类型不符、枚举外值。
     *
     * @param  array<string, mixed>  $outputs
     * @return list<string>
     */
    public function violations(ToolDefinition $def, array $outputs): array
    {
        $errors = [];
        foreach ($def->outputs as $p) {
            if (! array_key_exists($p->key, $outputs)) {
                $errors[] = "缺少出参 \"{$p->key}\"（{$p->label}），认不出也要给 null";

                continue;
            }
            $v = $outputs[$p->key];
            if ($v === null) {
                continue;
            }
            switch ($p->type) {
                case 'enum':
                    if ($p->enum !== [] && is_string($v) && ! in_array($v, $p->enum, true) && $this->closest($v, $p->enum) === null) {
                        $errors[] = "\"{$p->key}\" 的值「{$v}」不在选项内，只能是：".implode(' / ', $p->enum).'，都不是就给 null';
                    }
                    break;
                case 'multi_enum':
                    if ($p->enum !== [] && is_array($v)) {
                        foreach ($v as $item) {
                            if (is_string($item) && ! in_array($item, $p->enum, true) && $this->closest($item, $p->enum) === null) {
                                $errors[] = "\"{$p->key}\" 里的「{$item}」不在选项内，只能是：".implode(' / ', $p->enum);
                                break;
                            }
                        }
                    } elseif (! is_array($v)) {
                        $errors[] = "\"{$p->key}\" 必须是数组";
                    }
                    break;
                case 'table':
                    if (! is_array($v)) {
                        $errors[] = "\"{$p->key}\" 必须是对象数组（每行一个对象）";
                    }
                    break;
                case 'number':
                    if (! is_numeric($v) && ! (is_string($v) && preg_match('/-?\d/', $v) === 1)) {
                        $errors[] = "\"{$p->key}\" 应为数字";
                    }
                    break;
            }
        }

        return $errors;
    }

    /** 与枚举的最接近项（相似度 ≥ 0.8 或包含关系），用于宽松匹配；无则 null */
    public function closest(string $value, array $enum): ?string
    {
        $v = $this->fold($value);
        if ($v === '') {
            return null;
        }
        $best = null;
        $bestScore = 0.0;
        foreach ($enum as $opt) {
            $o = $this->fold((string) $opt);
            if ($o === $v) {
                return (string) $opt;
            }
            if ($o !== '' && (str_contains($v, $o) || str_contains($o, $v))) {
                $score = min(mb_strlen($o), mb_strlen($v)) / max(mb_strlen($o), mb_strlen($v));
                $score = max($score, 0.8);
            } else {
                similar_text($v, $o, $pct);
                $score = $pct / 100;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = (string) $opt;
            }
        }

        return $bestScore >= 0.8 ? $best : null;
    }

    private function fold(string $s): string
    {
        return mb_strtolower(preg_replace('/[\s\p{P}]+/u', '', $s) ?? '');
    }

    private function typeHint(ParamSpec $p): string
    {
        return match ($p->type) {
            'number' => '数字或 null',
            'boolean' => 'true / false / null',
            'date' => '"YYYY-MM-DD" 或 null',
            'datetime' => '"YYYY-MM-DD HH:mm:ss" 或 null',
            'enum' => '"'.implode('" | "', $p->enum).'" | null',
            'multi_enum' => '["'.implode('", "', $p->enum).'"] 的子集',
            'table' => '[ {'.implode(', ', array_map(static fn (ParamSpec $c): string => '"'.$c->key.'": '.$c->label, $p->item)).'}, ... ]',
            'member', 'department' => '"姓名 / 部门名" 或 null',
            default => '"文本" 或 null',
        };
    }

    private function schemaOf(ParamSpec $p): array
    {
        return match ($p->type) {
            'number' => ['type' => ['number', 'null']],
            'boolean' => ['type' => ['boolean', 'null']],
            'enum' => ['type' => ['string', 'null'], 'enum' => [...$p->enum, null]],
            'multi_enum' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $p->enum]],
            'table' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => array_combine(
                array_map(static fn (ParamSpec $c): string => $c->key, $p->item),
                array_map(fn (ParamSpec $c): array => $this->schemaOf($c), $p->item),
            ) ?: []]],
            default => ['type' => ['string', 'null']],
        };
    }
}
