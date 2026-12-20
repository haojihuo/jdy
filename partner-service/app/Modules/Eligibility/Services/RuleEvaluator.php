<?php

namespace App\Modules\Eligibility\Services;

use App\Modules\Eligibility\Metrics\MetricCatalog;

/**
 * 条件树求值（P2 §2.1、§2.3）。树最多两层：根分组 {logic, items:[条件|分组]}，分组下只能是条件。
 *
 * 叶子两种：
 *   指标叶 {metric, params?, cmp, value?, label?}
 *   变量叶 {var:"form.n1.field_1" | "review.n2.result" | "apply.plan_code" …, cmp, value?, label?}（流程条件节点用）
 * cmp ∈ eq ne gte lte gt lt in not_in contains contains_any true false
 *
 * 结果每个叶子带契约 §2 的 {key, name, required, actual, passed, guide_url}，以及 P2 的 label/progress/source_time/guide。
 */
class RuleEvaluator
{
    public const CMPS = ['eq', 'ne', 'gte', 'lte', 'gt', 'lt', 'in', 'not_in', 'contains', 'contains_any', 'true', 'false'];

    private const CMP_TEXT = ['eq' => '=', 'ne' => '≠', 'gte' => '≥', 'lte' => '≤', 'gt' => '>', 'lt' => '<', 'in' => '属于', 'not_in' => '不属于', 'contains' => '包含', 'contains_any' => '包含任一', 'true' => '是', 'false' => '否'];

    public function __construct(private readonly MetricService $metrics) {}

    /**
     * @param  callable(string):mixed|null  $varResolver  变量叶取值
     * @param  array<string, array{text?:?string, route?:?string}>  $guideOverrides
     * @return array{passed:bool, evaluated_at:string, progress:float, items:list<array<string, mixed>>}
     */
    public function evaluate(array $tree, int $companyId, bool $force = false, ?callable $varResolver = null, array $guideOverrides = []): array
    {
        if ($tree === [] || ! isset($tree['items'])) {
            return ['passed' => true, 'evaluated_at' => now()->toDateTimeString(), 'progress' => 1.0, 'items' => []];
        }
        $root = $this->group($tree, $companyId, $force, $varResolver, $guideOverrides, 0);
        // 顶部总进度 = 已满足叶子数 / 叶子总数（OR 分组算 1 个）
        $total = 0;
        $met = 0;
        foreach ($root['items'] as $it) {
            $total++;
            $met += $it['passed'] ? 1 : 0;
        }

        return [
            'passed' => $root['passed'],
            'evaluated_at' => now()->toDateTimeString(),
            'progress' => $total === 0 ? 1.0 : round($met / $total, 4),
            'items' => $root['items'],
        ];
    }

    /** 不满足的叶子（给 412 ELIGIBILITY_NOT_MET 的 data.items）；OR 分组整体不满足时列出其全部叶子 @return list<array<string, mixed>> */
    public static function failedLeaves(array $result): array
    {
        $out = [];
        foreach ($result['items'] ?? [] as $it) {
            if ($it['passed']) {
                continue;
            }
            if (isset($it['group'])) {
                foreach ($it['items'] as $leaf) {
                    $out[] = self::contractLeaf($leaf);
                }
            } else {
                $out[] = self::contractLeaf($it);
            }
        }

        return $out;
    }

    private static function contractLeaf(array $l): array
    {
        return ['key' => $l['key'], 'name' => $l['name'], 'required' => $l['required'], 'actual' => $l['actual'], 'passed' => $l['passed'], 'guide_url' => $l['guide_url']];
    }

    private function group(array $g, int $companyId, bool $force, ?callable $vr, array $go, int $depth): array
    {
        $logic = strtoupper((string) ($g['logic'] ?? 'AND')) === 'OR' ? 'OR' : 'AND';
        $items = [];
        foreach ((array) ($g['items'] ?? []) as $it) {
            if (! is_array($it)) {
                continue;
            }
            if (isset($it['items'])) {
                // 第三层及以上不支持：按 P2 只允许两层，更深的直接当不满足（发布校验会拦）
                $items[] = $depth >= 1
                    ? ['group' => 'AND', 'label' => '不支持的嵌套', 'passed' => false, 'progress' => 0, 'items' => []]
                    : $this->group($it, $companyId, $force, $vr, $go, $depth + 1);
            } else {
                $items[] = $this->leaf($it, $companyId, $force, $vr, $go);
            }
        }
        $passes = array_map(static fn ($i) => (bool) $i['passed'], $items);
        $passed = $items === [] ? true : ($logic === 'OR' ? in_array(true, $passes, true) : ! in_array(false, $passes, true));
        $progress = $items === [] ? 1.0 : ($logic === 'OR'
            ? max(array_map(static fn ($i) => (float) $i['progress'], $items))
            : array_sum(array_map(static fn ($i) => (float) $i['progress'], $items)) / count($items));

        return ['group' => $logic, 'label' => (string) ($g['label'] ?? ($logic === 'OR' ? '满足其一' : '全部满足')), 'passed' => $passed, 'progress' => round($progress, 4), 'items' => $items];
    }

    private function leaf(array $c, int $companyId, bool $force, ?callable $vr, array $go): array
    {
        $cmp = in_array($c['cmp'] ?? '', self::CMPS, true) ? $c['cmp'] : 'true';
        $target = $c['value'] ?? null;
        if (isset($c['var'])) {
            $key = (string) $c['var'];
            $name = (string) ($c['label'] ?? $key);
            $actual = $vr !== null ? $vr($key) : null;
            $available = true;
            $note = null;
            $sourceTime = now()->toDateTimeString();
            $guide = ['text' => null, 'route' => null];
            $unit = '';
        } else {
            $key = (string) ($c['metric'] ?? '');
            $def = MetricCatalog::get($key);
            $name = (string) ($def['name'] ?? $key);
            $v = $this->metrics->value($companyId, $key, self::repairParams($key, (array) ($c['params'] ?? [])), $force);
            $actual = $v['value'];
            $available = $v['available'];
            $note = $v['note'];
            $sourceTime = $v['source_time'];
            $guide = array_merge($def['guide'] ?? ['text' => null, 'route' => null], (array) ($go[$key] ?? []), (array) ($c['guide'] ?? []));
            $unit = (string) ($def['unit'] ?? '');
        }
        $passed = $available && self::compare($actual, $cmp, $target);
        $required = in_array($cmp, ['true', 'false'], true) ? ($cmp === 'true') : $target;

        return [
            'key' => $key,
            'name' => $name,
            'label' => (string) ($c['label'] ?? self::label($name, $cmp, $target, $unit)),
            'cmp' => $cmp,
            'required' => $required,
            'actual' => $actual,
            'passed' => $passed,
            'available' => $available,
            'note' => $available ? null : ($note ?? '暂不可用'),
            'progress' => self::progress($actual, $cmp, $target, $passed),
            'unit' => $unit,
            'source_time' => $sourceTime,
            'guide' => $guide,
            'guide_url' => $guide['route'] ?? null,
        ];
    }

    private static function label(string $name, string $cmp, mixed $target, string $unit): string
    {
        if ($cmp === 'true') {
            return $name;
        }
        if ($cmp === 'false') {
            return '不'.$name;
        }
        $t = is_array($target) ? implode('、', array_map('strval', $target)) : (string) $target;

        return $name.' '.self::CMP_TEXT[$cmp].' '.$t.$unit;
    }

    private static function progress(mixed $actual, string $cmp, mixed $target, bool $passed): float
    {
        if ($passed) {
            return 1.0;
        }
        if (in_array($cmp, ['gte', 'gt'], true) && is_numeric($actual) && is_numeric($target) && (float) $target > 0) {
            return round(max(0, min(1, (float) $actual / (float) $target)), 4);
        }

        return 0.0;
    }

    public static function compare(mixed $a, string $cmp, mixed $b): bool
    {
        $lower = static fn ($v) => is_string($v) ? mb_strtolower($v) : $v;
        switch ($cmp) {
            case 'true':
                return $a === true || $a === 1 || $a === '1' || $a === 'true' || (is_numeric($a) && (float) $a > 0 && ! is_string($a));
            case 'false':
                return $a === false || $a === 0 || $a === '0' || $a === 'false' || $a === null;
            case 'eq':
                return is_numeric($a) && is_numeric($b) ? (float) $a == (float) $b : (string) json_encode($a) === (string) json_encode($b) || (is_scalar($a) && is_scalar($b) && (string) $a === (string) $b);
            case 'ne':
                return ! self::compare($a, 'eq', $b);
            case 'gte': case 'lte': case 'gt': case 'lt':
                if (! is_numeric($a) || ! is_numeric($b)) {
                    return false;
                }
                $x = (float) $a;
                $y = (float) $b;

                return match ($cmp) { 'gte' => $x >= $y, 'lte' => $x <= $y, 'gt' => $x > $y, default => $x < $y };
            case 'in':
                return is_array($b) && (is_array($a) ? array_intersect(array_map('strval', $a), array_map('strval', $b)) === array_map('strval', $a) && $a !== [] : in_array((string) $a, array_map('strval', $b), true));
            case 'not_in':
                return ! self::compare($a, 'in', $b);
            case 'contains':
                // 文本：包含全部关键词；数组：包含全部元素
                $need = is_array($b) ? $b : [$b];
                foreach ($need as $n) {
                    if (is_array($a) ? ! in_array($lower((string) $n), array_map($lower, array_map('strval', $a)), true) : ! str_contains((string) $lower((string) $a), (string) $lower((string) $n))) {
                        return false;
                    }
                }

                return $need !== [];
            case 'contains_any':
                foreach ((is_array($b) ? $b : [$b]) as $n) {
                    if (is_array($a) ? in_array($lower((string) $n), array_map($lower, array_map('strval', $a)), true) : str_contains((string) $lower((string) $a), (string) $lower((string) $n))) {
                        return true;
                    }
                }

                return false;
        }

        return false;
    }

    /**
     * 树结构校验（门槛保存、流程发布 V4 用）。
     *
     * @return list<string> 错误信息
     */
    public static function validateTree(array $tree, bool $allowVars = false): array
    {
        $errs = [];
        if ($tree === []) {
            return [];
        }
        if (! isset($tree['items']) || ! is_array($tree['items'])) {
            return ['条件树根节点必须是分组 {logic, items}'];
        }
        $walk = static function (array $g, int $depth) use (&$walk, &$errs, $allowVars): void {
            if (! in_array(strtoupper((string) ($g['logic'] ?? 'AND')), ['AND', 'OR'], true)) {
                $errs[] = '分组逻辑只能是 AND 或 OR';
            }
            foreach ($g['items'] as $it) {
                if (! is_array($it)) {
                    $errs[] = '条件格式不对';

                    continue;
                }
                if (isset($it['items'])) {
                    if ($depth >= 1) {
                        $errs[] = '条件最多两层分组';

                        continue;
                    }
                    $walk($it, $depth + 1);

                    continue;
                }
                if (isset($it['var'])) {
                    if (! $allowVars) {
                        $errs[] = '门槛里不能引用流程变量';
                    }
                } elseif (MetricCatalog::get((string) ($it['metric'] ?? '')) === null) {
                    $errs[] = '未知指标：'.($it['metric'] ?? '');
                }
                if (! in_array($it['cmp'] ?? '', self::CMPS, true)) {
                    $errs[] = '比较符不对：'.($it['cmp'] ?? '');
                }
            }
        };
        $walk($tree, 0);

        return $errs;
    }

    /**
     * 兼容旧前端存坏的参数（R3 P1-7）：平台端条件编辑器曾按 p.key 写参数，而目录里参数键叫 name，
     * 于是存成 {"undefined": 值}。指标只有一个参数时把这个值还给它；多个参数无法判断归属，丢掉，回落默认值。
     * 其余不认识的键原样保留（不影响 compute）。
     */
    public static function repairParams(string $metric, array $params): array
    {
        if (! array_key_exists('undefined', $params)) {
            return $params;
        }
        $bad = $params['undefined'];
        unset($params['undefined']);
        $defs = (array) (MetricCatalog::get($metric)['params'] ?? []);
        if (count($defs) === 1) {
            $name = (string) ($defs[0]['name'] ?? '');
            if ($name !== '' && ! array_key_exists($name, $params)) {
                $params[$name] = $bad;
            }
        }

        return $params;
    }

    /** 整棵树修参数（保存门槛、保存流程定义时调用，存下来的就是正确形状） */
    public static function repairTree(array $tree): array
    {
        if (isset($tree['items']) && is_array($tree['items'])) {
            foreach ($tree['items'] as $i => $it) {
                if (is_array($it)) {
                    $tree['items'][$i] = self::repairTree($it);
                }
            }

            return $tree;
        }
        if (isset($tree['metric']) && isset($tree['params']) && is_array($tree['params'])) {
            $tree['params'] = self::repairParams((string) $tree['metric'], $tree['params']);
            if ($tree['params'] === []) {
                unset($tree['params']);
            }
        }

        return $tree;
    }

    /** 树里引用的指标叶（预计算用） @return list<array{metric:string, params:array}> */
    public static function metricLeaves(array $tree): array
    {
        $out = [];
        $walk = static function (array $g) use (&$walk, &$out): void {
            foreach ((array) ($g['items'] ?? []) as $it) {
                if (is_array($it) && isset($it['items'])) {
                    $walk($it);
                } elseif (is_array($it) && isset($it['metric'])) {
                    $out[] = ['metric' => (string) $it['metric'], 'params' => self::repairParams((string) $it['metric'], (array) ($it['params'] ?? []))];
                }
            }
        };
        $walk($tree);

        return $out;
    }
}
