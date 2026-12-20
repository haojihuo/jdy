<?php

namespace Jdy2\TenantKit\Mapping;

use Jdy2\TenantKit\Diff\FieldTypes;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * 字段映射（M3 §3.2 requires.fields、§4.3「挂到已有表单」）。
 *
 * 导出方向 abstractRefs()：模板包里凡是引用目标表单字段的地方（审批条件 fieldId、打印绑定 fieldCode、数据流 select_field_codes、
 * AI 小工具绑定），改写成 {"$field": "f.level", "as": "id"|"code"}，同时生成字段需求清单。
 *
 * 安装方向 map()：字段需求 → 目标表单字段。算法（M3 §4.3）：
 *   1. 标题完全相同（去空白）且类型兼容 → 1.0；
 *   2. 同义词表 → 0.95；
 *   3. 类型兼容且标题相似度（汉字二元组 Dice 系数）≥ 0.8 → 相似度；
 * 类型不兼容的一律拒绝（即使标题相同）；必填需求没找到 → missing_required（阻断，或让用户选「自动补字段」= addFields()）。
 * 用户在向导里确认 / 改选的结果用 $overrides 传入，同样校验类型。
 */
final class FieldMapper
{
    /** 值是字段 id 的键（审批条件、字段权限、成员字段审批人、AI 绑定入参 / 出参） */
    public const ID_KEYS = ['fieldId', 'memberFieldId', 'deptFieldId', 'targetFieldId', 'carrySelfTo'];

    /** 值是字段 code 的键（打印绑定、数据源 / 数据流字段） */
    public const CODE_KEYS = ['fieldCode', 'field_code', 'source_column'];

    /** 值是字段 code 列表的键 */
    public const CODE_LIST_KEYS = ['select_field_codes', 'formMemberFieldKeys'];

    public const THRESHOLD = 0.8;

    /** 内置同义词组（可由调用方追加：market 的 mkt_synonyms） */
    public const SYNONYMS = [
        ['负责人', '责任人', '整改负责人', '整改人'],
        ['金额', '费用', '整改金额', '整改费用'],
        ['日期', '时间'],
        ['等级', '级别', '隐患等级', '风险等级'],
        ['备注', '说明', '描述'],
        ['图片', '照片', '现场照片'],
        ['地点', '位置', '区域', '所在区域'],
        ['电话', '手机', '联系电话', '手机号'],
        ['申请人', '提交人', '发起人'],
        ['部门', '所属部门'],
    ];

    /**
     * @param  list<array<string, mixed>>  $fields  目标（源）表单的 fieldSchema
     * @param  list<array<string, mixed>>  $spec  [{source: code, key, label?, required?, type?, options_hint?}]
     * @return array{requires: list<array<string, mixed>>, unknown: list<string>}
     */
    public static function abstractRefs(PortablePackage $pkg, array $fields, array $spec): array
    {
        $byId = [];
        $byCode = [];
        foreach ($fields as $f) {
            $byId[(string) $f['id']] = $f;
            if (($f['code'] ?? '') !== '') {
                $byCode[(string) $f['code']] = $f;
            }
        }
        $keyOfCode = [];
        foreach ($spec as $s) {
            $keyOfCode[(string) $s['source']] = (string) $s['key'];
        }
        $auto = $spec === [];
        $used = [];
        $unknown = [];
        $keyFor = function (array $f) use (&$keyOfCode, $auto, &$used, &$unknown): ?string {
            $code = (string) ($f['code'] ?? $f['id']);
            if (! isset($keyOfCode[$code])) {
                if (! $auto) {
                    $unknown[$code] = true;

                    return null;
                }
                $keyOfCode[$code] = 'f.'.preg_replace('/[^A-Za-z0-9_]+/', '_', $code);
            }
            $used[$code] = true;

            return $keyOfCode[$code];
        };
        $walk = function (mixed $v, ?string $key) use (&$walk, $byId, $byCode, $keyFor): mixed {
            if (! is_array($v)) {
                if ($key !== null && is_string($v)) {
                    if (in_array($key, self::ID_KEYS, true) && isset($byId[$v])) {
                        $k = $keyFor($byId[$v]);

                        return $k === null ? $v : ['$field' => $k, 'as' => 'id'];
                    }
                    if (in_array($key, self::CODE_KEYS, true) && isset($byCode[$v])) {
                        $k = $keyFor($byCode[$v]);

                        return $k === null ? $v : ['$field' => $k, 'as' => 'code'];
                    }
                }

                return $v;
            }
            if (isset($v['$field']) || isset($v['$ref']) || isset($v['$role'])) {
                return $v;
            }
            if ($key !== null && in_array($key, self::CODE_LIST_KEYS, true) && array_is_list($v)) {
                foreach ($v as $i => $c) {
                    if (is_string($c) && isset($byCode[$c])) {
                        $k = $keyFor($byCode[$c]);
                        if ($k !== null) {
                            $v[$i] = ['$field' => $k, 'as' => 'code'];
                        }
                    }
                }

                return $v;
            }
            foreach ($v as $k => $x) {
                $v[$k] = $walk($x, is_string($k) ? $k : null);
            }

            return $v;
        };
        foreach ($pkg->objects as $k => $o) {
            if (in_array($o['type'], ['system', 'column', 'form', 'publish_scope', 'page'], true)) {
                continue;
            }
            $pkg->objects[$k]['data'] = $walk($o['data'], null);
        }

        $requires = [];
        $specByCode = [];
        foreach ($spec as $s) {
            $specByCode[(string) $s['source']] = $s;
        }
        foreach (array_keys($used) as $code) {
            $f = $byCode[$code] ?? $byId[$code] ?? [];
            $s = $specByCode[$code] ?? [];
            $opts = [];
            foreach ((array) ($f['specialSettings']['options'] ?? []) as $o) {
                $opts[] = is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o;
            }
            $requires[] = array_filter([
                'key' => $keyOfCode[$code],
                'label' => (string) ($s['label'] ?? $f['label'] ?? $code),
                'type' => array_values((array) ($s['type'] ?? [(string) ($f['type'] ?? 'input_text')])),
                'required' => (bool) ($s['required'] ?? true),
                'options_hint' => $s['options_hint'] ?? ($opts !== [] ? $opts : null),
            ], static fn ($x) => $x !== null);
        }
        usort($requires, static fn ($a, $b) => strcmp($a['key'], $b['key']));

        return ['requires' => $requires, 'unknown' => array_keys($unknown)];
    }

    /**
     * @param  list<array<string, mixed>>  $requires  manifest.requires.fields
     * @param  list<array<string, mixed>>  $target  目标表单 fieldSchema
     * @param  array<string, string>  $overrides  需求键 → 目标字段 id（用户在向导里改选的）
     * @param  list<list<string>>  $synonyms  追加的同义词组
     * @return array{map: array<string, array{id: string, code: string, label: string, score: float, how: string}>, missing_required: list<string>, missing_optional: list<string>, rejected: list<array<string, string>>}
     */
    public function map(array $requires, array $target, array $overrides = [], array $synonyms = []): array
    {
        $groups = array_merge(self::SYNONYMS, $synonyms);
        $fields = [];
        foreach ($target as $f) {
            if (is_array($f) && isset($f['id']) && ($f['visible'] ?? true) !== false) {
                $fields[(string) $f['id']] = $f;
            }
        }
        $taken = [];
        $map = [];
        $rejected = [];
        $missingReq = [];
        $missingOpt = [];
        foreach ($requires as $r) {
            $key = (string) $r['key'];
            $types = array_values((array) ($r['type'] ?? []));
            if (isset($overrides[$key])) {
                $f = $fields[(string) $overrides[$key]] ?? null;
                if ($f === null) {
                    $rejected[] = ['key' => $key, 'field' => (string) $overrides[$key], 'reason' => '目标表单没有这个字段'];
                } elseif (! self::typeOk($types, (string) ($f['type'] ?? ''))) {
                    $rejected[] = ['key' => $key, 'field' => (string) $f['id'], 'reason' => '类型不兼容：需要 '.implode('/', $types).'，目标是 '.($f['type'] ?? '')];
                } else {
                    $map[$key] = self::entry($f, 1.0, 'manual');
                    $taken[(string) $f['id']] = true;

                    continue;
                }
            }
            $best = null;
            foreach ($fields as $id => $f) {
                if (isset($taken[$id])) {
                    continue;
                }
                $label = self::norm((string) ($f['label'] ?? ''));
                $want = self::norm((string) ($r['label'] ?? ''));
                $score = 0.0;
                $how = '';
                if ($label === $want && $want !== '') {
                    $score = 1.0;
                    $how = 'label';
                } elseif (self::synonymous($want, $label, $groups)) {
                    $score = 0.95;
                    $how = 'synonym';
                } else {
                    $sim = self::similarity($want, $label);
                    if ($sim >= self::THRESHOLD) {
                        $score = $sim;
                        $how = 'similar';
                    }
                }
                if ($score <= 0) {
                    continue;
                }
                if (! self::typeOk($types, (string) ($f['type'] ?? ''))) {
                    if ($how === 'label') {
                        $rejected[] = ['key' => $key, 'field' => (string) $id, 'reason' => '标题相同但类型不兼容：需要 '.implode('/', $types).'，目标是 '.($f['type'] ?? '')];
                    }

                    continue;
                }
                if ($best === null || $score > $best[0]) {
                    $best = [$score, $how, $f];
                }
            }
            if ($best !== null) {
                $map[$key] = self::entry($best[2], $best[0], $best[1]);
                $taken[(string) $best[2]['id']] = true;
            } elseif ((bool) ($r['required'] ?? true)) {
                $missingReq[] = $key;
            } else {
                $missingOpt[] = $key;
            }
        }

        return ['map' => $map, 'missing_required' => $missingReq, 'missing_optional' => $missingOpt, 'rejected' => $rejected];
    }

    /**
     * 「在目标表单补字段」：为缺少的需求生成字段定义（追加到目标表单，定义再存一版），code 从目标表单水位线往后发，
     * 不和包里的 code 混用（M3 §3.3）。返回 [新 fieldSchema 片段, 新水位线, 需求键 → {id, code}]。
     *
     * @param  list<array<string, mixed>>  $requires
     * @param  list<string>  $keys
     * @return array{fields: list<array<string, mixed>>, code_seq: int, map: array<string, array{id: string, code: string}>}
     */
    public function addFields(array $requires, array $keys, int $codeSeq, int $order = 1000): array
    {
        $out = [];
        $map = [];
        foreach ($requires as $r) {
            if (! in_array((string) $r['key'], $keys, true)) {
                continue;
            }
            $codeSeq++;
            $type = (string) (((array) ($r['type'] ?? ['input_text']))[0] ?? 'input_text');
            $settings = [];
            if (! empty($r['options_hint'])) {
                $settings['options'] = array_map(static fn ($l) => ['label' => (string) $l], (array) $r['options_hint']);
            }
            $f = ['id' => 'fld_mk'.$codeSeq, 'code' => 'field_'.$codeSeq, 'type' => $type, 'label' => (string) ($r['label'] ?? $r['key']), 'order' => $order + $codeSeq, 'visible' => true, 'required' => false, 'readonly' => false, 'parentId' => null, 'tabId' => null, 'layoutSpan' => '1/2', 'specialSettings' => $settings];
            $out[] = $f;
            $map[(string) $r['key']] = ['id' => $f['id'], 'code' => $f['code']];
        }

        return ['fields' => $out, 'code_seq' => $codeSeq, 'map' => $map];
    }

    /**
     * 映射结果 → InstallScope::fieldMap
     *
     * @param  array<string, array<string, mixed>>  $map
     * @return array<string, array{id: string, code: string}>
     */
    public static function scopeMap(array $map): array
    {
        $out = [];
        foreach ($map as $k => $m) {
            $out[$k] = ['id' => (string) $m['id'], 'code' => (string) $m['code']];
        }

        return $out;
    }

    /** @param list<string> $types */
    public static function typeOk(array $types, string $target): bool
    {
        if ($types === []) {
            return true;
        }
        foreach ($types as $t) {
            if ($t === $target || (FieldTypes::compatible($t, $target) && FieldTypes::compatible($target, $t))) {
                return true;
            }
        }

        return false;
    }

    private static function entry(array $f, float $score, string $how): array
    {
        return ['id' => (string) $f['id'], 'code' => (string) ($f['code'] ?? ''), 'label' => (string) ($f['label'] ?? ''), 'score' => round($score, 3), 'how' => $how];
    }

    public static function norm(string $s): string
    {
        return mb_strtolower((string) preg_replace('/[\s\p{P}]+/u', '', $s));
    }

    private static function synonymous(string $a, string $b, array $groups): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        foreach ($groups as $g) {
            $g = array_map([self::class, 'norm'], $g);
            if (in_array($a, $g, true) && in_array($b, $g, true)) {
                return true;
            }
        }

        return false;
    }

    /** 汉字二元组 Dice 系数（单字时按字符集合） */
    public static function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }
        $grams = static function (string $s): array {
            $chars = mb_str_split($s);
            if (count($chars) < 2) {
                return $chars;
            }
            $out = [];
            for ($i = 0; $i < count($chars) - 1; $i++) {
                $out[] = $chars[$i].$chars[$i + 1];
            }

            return $out;
        };
        $x = $grams($a);
        $y = $grams($b);
        $inter = 0;
        $pool = array_count_values($y);
        foreach ($x as $g) {
            if (($pool[$g] ?? 0) > 0) {
                $inter++;
                $pool[$g]--;
            }
        }

        return (2 * $inter) / (count($x) + count($y));
    }
}
