<?php

namespace App\Jdy2Formula;

/**
 * 表单定义 → 字段树，以及提交的数据 ↔ 字段 id 的换算。
 * 层级和先后照电脑端 schema-state.ts 的 inflateFields，默认值方式照 default-value-utils.ts，
 * 关联隐藏照 relation-attribute-utils.ts 的 clearHiddenFieldValues。
 */
final class FieldTree
{
    /** @var list<FieldNode> */
    public array $roots = [];

    /** @var array<string, FieldNode> */
    public array $byId = [];

    /** @var list<FieldNode> 主表和标签页里的字段（不含子表、查询、分割线），按出现先后 */
    public array $flat = [];

    /** @var list<FieldNode> */
    public array $subforms = [];

    public bool $hasFormula = false;

    /** @param array<int, mixed> $schema */
    public function __construct(array $schema)
    {
        $items = [];
        foreach ($schema as $f) {
            if (is_array($f) && is_scalar($f['id'] ?? null) && (string) $f['id'] !== '') {
                $items[] = $f;
            }
        }
        usort($items, static fn (array $a, array $b): int => self::orderOf($a) <=> self::orderOf($b));
        foreach ($items as $f) {
            $this->byId[(string) $f['id']] = self::node($f);
        }
        $seen = [];
        foreach ($items as $f) {
            $id = (string) $f['id'];
            $node = $this->byId[$id];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $parent = is_scalar($f['parentId'] ?? null) ? ($this->byId[(string) $f['parentId']] ?? null) : null;
            if ($parent !== null && $parent !== $node) {
                $parent->children[] = $node;
                $node->parent = $parent;
            } else {
                $this->roots[] = $node;
            }
        }
        $this->walk($this->roots, null);
    }

    private static function orderOf(array $f): float
    {
        $n = Js::numOf(is_scalar($f['order'] ?? null) ? $f['order'] : 0);

        return is_nan($n) ? 0.0 : $n;
    }

    /** @param list<FieldNode> $nodes */
    private function walk(array $nodes, ?FieldNode $subform, int $depth = 0): void
    {
        if ($depth > 32) {
            return;
        }
        foreach ($nodes as $n) {
            $n->subform = $subform;
            $this->hasFormula = $this->hasFormula || $n->isFormula();
            if ($n->type === 'subform') {
                $this->subforms[] = $n;
                $this->walk($n->children, $n, $depth + 1);
            } elseif ($n->type === 'tabs') {
                $this->walk($n->children, $subform, $depth + 1);
            } elseif ($subform === null && $n->type !== 'divider' && $n->type !== 'query') {
                $this->flat[] = $n;
            }
        }
    }

    private static function node(array $f): FieldNode
    {
        $type = is_scalar($f['type'] ?? null) ? trim((string) $f['type']) : '';
        $type = ['relation_data' => 'query', 'relation_subtable' => 'subform'][$type] ?? $type;
        $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
        $code = is_string($f['code'] ?? null) ? Js::trim($f['code']) : '';
        $label = is_scalar($f['label'] ?? null) ? (string) $f['label'] : '';
        $n = new FieldNode((string) $f['id'], $code, $label, $type, ($f['visible'] ?? true) !== false, ($f['readonly'] ?? false) === true, $ss);
        $name = is_string($f['name'] ?? null) ? trim($f['name']) : '';
        $n->keys = array_values(array_unique(array_filter([$code, $n->id, $name], static fn (string $k): bool => $k !== '')));

        $live = is_string($ss['formulaText'] ?? null) ? Js::trim($ss['formulaText']) : '';
        $own = is_scalar($ss['defaultFormulaText'] ?? null) ? Js::trim((string) $ss['defaultFormulaText']) : '';
        $n->liveFormula = $live;
        $n->defaultFormula = FormulaText::normalizeRefs($own !== '' ? $own : $live);
        $n->mode = self::mode($ss, $n->defaultFormula !== '');

        $r = is_array($f['relationConfig'] ?? null) ? $f['relationConfig'] : [];
        if (($r['enabled'] ?? false) === true) {
            $src = self::text($r['sourceFieldId'] ?? '');
            $n->relation = [$src !== '' ? $src : self::text($r['sourceFieldKey'] ?? ''), self::text($r['value'] ?? '')];
        }

        return $n;
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? Js::trim(Js::str($v)) : '';
    }

    private static function mode(array $ss, bool $formula): string
    {
        $explicit = in_array($ss['defaultMode'] ?? null, ['custom', 'linkage', 'formula'], true) ? $ss['defaultMode'] : 'none';
        $has = ['formula' => $formula, 'linkage' => self::linked($ss['defaultLinkage'] ?? null), 'custom' => ! in_array($ss['defaultValue'] ?? null, [null, '', []], true)];
        if ($has[$explicit] ?? false) {
            return $explicit;
        }
        foreach ($has as $mode => $ok) {
            if ($ok) {
                return $mode;
            }
        }

        return $explicit;
    }

    private static function linked(mixed $raw): bool
    {
        if (! is_array($raw)) {
            return false;
        }
        $pick = static fn (string ...$keys): string => array_reduce($keys, static fn (string $c, string $k): string => $c !== '' ? $c : (is_scalar($raw[$k] ?? null) ? (string) $raw[$k] : ''), '');

        return (float) $pick('sourceSystemId', 'source_system_id') > 0 && (float) $pick('sourceColumnId', 'source_column_id') > 0
            && $pick('sourceFieldId', 'source_field_id', 'sourceDisplayPath', 'source_display_path') !== '';
    }

    /** 这一行数据里，这个字段用的是哪个键；没有带返回 null */
    public static function keyIn(FieldNode $n, array $values): ?string
    {
        foreach ($n->keys as $k) {
            if (array_key_exists($k, $values)) {
                return $k;
            }
        }

        return null;
    }

    /**
     * 提交或库里的数据 → 以字段 id 为键的一份（子表是行的列表）。
     *
     * @return array<string, mixed>
     */
    public function model(array $root, array $subforms): array
    {
        $model = [];
        foreach ($this->byId as $id => $n) {
            if ($n->type === 'subform') {
                $key = self::keyIn($n, $subforms);
                $rows = $key !== null && is_array($subforms[$key]) ? $subforms[$key] : [];
                $model[$id] = [];
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $model[$id][] = self::rowModel($n, $row);
                    }
                }
            } elseif ($n->subform === null && ($key = self::keyIn($n, $root)) !== null) {
                $model[$id] = self::value($root[$key]);
            }
        }

        return $model;
    }

    /** @return array<string, mixed> */
    public static function rowModel(FieldNode $subform, array $row): array
    {
        $out = [];
        foreach ($subform->children as $c) {
            $key = self::keyIn($c, $row);
            if ($key !== null) {
                $out[$c->id] = self::value($row[$key]);
            }
        }

        return $out;
    }

    private static function value(mixed $v): mixed
    {
        return is_int($v) ? (float) $v : $v;
    }

    /** 关联隐藏的字段在页面上会被清空，算公式前同样清掉；返回被隐藏的主表字段 id */
    public function clearHidden(array &$model): array
    {
        $hidden = [];
        for ($pass = 0; $pass < 50; $pass++) {
            if (! $this->clearPass($this->roots, $model, $model, null, false, $hidden)) {
                break;
            }
        }

        return $hidden;
    }

    /**
     * @param  list<FieldNode>  $nodes
     * @param  array<string, mixed>  $record  主表数据，或者子表的一行
     */
    private function clearPass(array $nodes, array &$record, array &$rootModel, ?FieldNode $subform, bool $parentHidden, array &$hidden): bool
    {
        $changed = false;
        foreach ($nodes as $n) {
            $visible = ! $parentHidden && $this->visible($n, $record, $rootModel, $subform);
            if (! $visible && $subform === null) {
                $hidden[$n->id] = true;
            }
            if (! $visible && array_key_exists($n->id, $record)) {
                unset($record[$n->id]);
                $changed = true;
            }
            if ($n->type === 'subform' && $subform === null) {
                if (is_array($record[$n->id] ?? null)) {
                    foreach (array_keys($record[$n->id]) as $i) {
                        $changed = $this->clearPass($n->children, $record[$n->id][$i], $rootModel, $n, false, $hidden) || $changed;
                    }
                }
            } elseif ($n->children !== []) {
                $changed = $this->clearPass($n->children, $record, $rootModel, $subform, ! $visible, $hidden) || $changed;
            }
        }

        return $changed;
    }

    private function visible(FieldNode $n, array $record, array $rootModel, ?FieldNode $subform): bool
    {
        // visible=false 的字段在浏览器里同样从数据里清掉；但它可能带着配置的默认值参与计算，这里只看关联
        if ($n->relation === null) {
            return $n->visible;
        }
        if (! $n->visible) {
            return false;
        }
        [$src, $want] = $n->relation;
        $source = $this->byId[$src] ?? null;
        if ($source === null || $source->type !== 'radio' || ! in_array($want, self::optionValues($source), true)) {
            return true; // 关联已失效：照常显示
        }
        if ($subform !== null && $source->subform === $subform) {
            return Js::str($record[$src] ?? '') === $want;
        }
        if ($source->subform === null) {
            return Js::str($rootModel[$src] ?? '') === $want;
        }
        foreach ((array) ($rootModel[$source->subform->id] ?? []) as $row) {
            if (is_array($row) && Js::str($row[$src] ?? '') === $want) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function optionValues(FieldNode $n): array
    {
        $out = [];
        $options = is_array($n->settings['options'] ?? null) ? array_values($n->settings['options']) : [];
        foreach ($options as $i => $o) {
            $value = is_array($o) ? self::text($o['value'] ?? '') : '';
            $label = is_array($o) ? self::text($o['label'] ?? '') : '';
            $out[] = $value !== '' ? $value : ($label !== '' ? $label : '选项'.($i + 1));
        }

        return $out;
    }
}
