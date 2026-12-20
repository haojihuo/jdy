<?php

namespace App\Jdy2Formula;

/**
 * 在一份数据上把表单里的公式都算一遍，等于电脑端「新增」页面停下来之后的样子。
 * 对应电脑端 default-value-formula-runtime.ts 的 applyDefaultFormulasToRuntimeModel（recalculate）
 * 和 apply-formulas-model.ts 的 computeFormulaUpdatesForFlatModel。
 */
final class FormulaRuntime
{
    private const CONTEXT_TYPES = ['input_text', 'textarea', 'number', 'radio', 'checkbox', 'select', 'multi_select', 'date_time'];

    /** 这些字段在页面内存里的样子和提交上来的不一定一样（对象、JSON 文本），公式用到它们的值时不下结论 */
    private const COMPLEX_TYPES = ['select_data', 'data_select', 'member_picker', 'member_multi', 'department_picker', 'department_multi', 'attachment', 'image_upload', 'rich_text', 'date_range'];

    private const UNSAFE = '/[+\-*\/,()\'"[\]]/';

    /** 公式没把握算准的：单元格 => 原因。主表 = 字段 id；子表 = 字段 id#行号 @var array<string, string> */
    public array $unsure = [];

    /** 公式没有结果（电脑端保留原来的值）的单元格 @var array<string, true> */
    public array $noResult = [];

    /** 用到当前时间的字段 id @var array<string, true> */
    public array $timed = [];

    /** 刚算的那一格所在的行，公式用到的列都是空的 */
    private bool $blankRow = false;

    /** 子表每格上次用到的值和结果 @var array<string, array{0: list<mixed>, 1: mixed, 2: bool, 3: ?string, 4: bool}> */
    private array $cells = [];

    /** @var list<string> 主表默认值公式的先后 */
    private array $defaultOrder = [];

    /** @var array<string, true> 成环的字段 */
    private array $blocked = [];

    /** @var array<string, list<string>> 子表 id => 公式列的先后 */
    private array $rowOrder = [];

    /** @var list<FieldNode> 主表和子表里能被公式按标签引用的字段，按先后 */
    private array $context = [];

    /** @var array<string, string> 标签 → 主表字段 id（实时公式用，取第一个） */
    private array $liveLabels = [];

    /** @var array<string, true> */
    private array $liveBlocked = [];

    /** @var array<string, list<string>> 字段 id => 它依赖的字段 id（两种公式合在一起） */
    public array $dependencies = [];

    /** @param  (callable(): float)|null  $random */
    public function __construct(
        private readonly FieldTree $tree,
        private readonly JsDate $dates,
        private readonly float $nowMs,
        private readonly float $deadline = INF,
        private readonly mixed $random = null,
    ) {
        $this->prepare();
    }

    private function prepare(): void
    {
        $this->collectContext($this->tree->roots);
        $graph = $this->graph();
        [$ordered, $this->blocked] = FormulaText::order($graph);
        foreach ($ordered as $id) {
            $n = $this->tree->byId[$id] ?? null;
            if ($n !== null && $n->mode === 'formula' && $n->subform === null && ! in_array($n->type, ['divider', 'query', 'subform', 'tabs'], true)) {
                $this->defaultOrder[] = $id;
            }
        }
        foreach ($this->tree->subforms as $sf) {
            $targets = [];
            foreach ($sf->children as $c) {
                if ($c->mode === 'formula' && $c->defaultFormula !== '' && ! isset($this->blocked[$c->id])) {
                    $targets[$c->id] = true;
                }
            }
            if ($targets === []) {
                continue;
            }
            // 电脑端排行内先后时只看这张子表自己的列
            $sub = [];
            foreach ($sf->children as $c) {
                $sub[$c->id] = array_values(array_filter($graph[$c->id] ?? [], fn (string $d): bool => ($this->tree->byId[$d]->subform ?? null) === $sf));
            }
            foreach (FormulaText::order($sub)[0] as $id) {
                if (isset($targets[$id])) {
                    $this->rowOrder[$sf->id][] = $id;
                }
            }
        }

        $live = [];
        foreach ($this->tree->flat as $n) {
            $label = Js::trim($n->label);
            if ($label !== '' && ! isset($this->liveLabels[$label])) {
                $this->liveLabels[$label] = $n->id;
            }
        }
        foreach ($this->tree->flat as $n) {
            $live[$n->id] = [];
            foreach ($n->liveFormula !== '' ? FormulaText::braceLabels($n->liveFormula) : [] as $label) {
                if (isset($this->liveLabels[$label])) {
                    $live[$n->id][] = $this->liveLabels[$label];
                }
            }
        }
        [, $this->liveBlocked] = FormulaText::order($live);
        foreach ($graph as $id => $deps) {
            $this->dependencies[(string) $id] = array_values(array_unique(array_merge($deps, $live[$id] ?? [])));
        }
    }

    /** @param list<FieldNode> $nodes */
    private function collectContext(array $nodes, int $depth = 0): void
    {
        foreach ($nodes as $n) {
            if (($n->type === 'subform' || $n->type === 'tabs') && $depth < 32) {
                $this->collectContext($n->children, $depth + 1);
            } elseif (in_array($n->type, self::CONTEXT_TYPES, true)) {
                $this->context[] = $n;
            }
        }
    }

    /** field-dependencies.ts 的 buildFieldDependencyGraph @return array<string, list<string>> */
    private function graph(): array
    {
        $entries = [];
        $walk = static function (array $nodes, ?FieldNode $owner, int $depth) use (&$walk, &$entries): void {
            foreach ($nodes as $n) {
                $entries[] = [$n, $owner];
                if ($depth < 32) {
                    $walk($n->children, $n->type === 'subform' ? $n : $owner, $depth + 1);
                }
            }
        };
        $walk($this->tree->roots, null, 0);
        $graph = [];
        foreach ($entries as [$field, $owner]) {
            $deps = [];
            $text = $field->mode === 'formula' ? $field->defaultFormula : '';
            $refs = $text === '' ? [] : FormulaText::refs($text);
            $candidates = $entries;
            if ($refs !== [] && $owner !== null) {
                $same = array_filter($entries, static fn (array $e): bool => $e[1] === $owner);
                $candidates = array_merge($same, array_filter($entries, static fn (array $e): bool => $e[1] !== $owner));
            }
            foreach ($refs as $r) {
                foreach ($candidates as [$c, $own]) {
                    if (self::refersTo($r['label'], $c, $own, $owner)) {
                        $deps[$c->id] = true;
                        break;
                    }
                }
            }
            $graph[$field->id] = array_map('strval', array_keys($deps));
        }

        return $graph;
    }

    private static function refersTo(string $ref, FieldNode $c, ?FieldNode $own, ?FieldNode $owner): bool
    {
        if ($owner !== null && $own !== null && $own !== $owner) {
            return false;
        }
        $label = Js::trim($c->label !== '' ? $c->label : $c->id);
        if ($own === null) {
            return $ref === $label || $ref === $c->id;
        }
        $prefix = Js::trim($own->label);

        return $ref === $prefix.'-'.$label || $ref === $prefix.'.'.$label || ($own === $owner && ($ref === $label || $ref === $c->id));
    }

    /** 用到了形状对不准的字段，而且它有值 */
    private function touchesComplex(FieldNode $n, array $model, ?array $row = null): bool
    {
        foreach ($this->dependencies[$n->id] ?? [] as $id) {
            $d = $this->tree->byId[$id];
            if (! in_array($d->type, self::COMPLEX_TYPES, true)) {
                continue;
            }
            $rows = $d->subform === null ? [$model] : ($row !== null ? [$row] : (array) ($model[$d->subform->id] ?? []));
            foreach ($rows as $values) {
                if (! self::emptyOperand($values[$id] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 公式互相引用成环，电脑端停算的字段 */
    public function stuck(FieldNode $n): bool
    {
        return isset($this->blocked[$n->id]) && ($n->liveFormula === '' || isset($this->liveBlocked[$n->id]));
    }

    /**
     * 全部重算到不再变化。
     *
     * @param  array<string, mixed>  $model
     * @param  bool  $liveFirst  两种算法都管着的字段听谁的：true = 实时公式
     * @return array<string, mixed>
     */
    public function settle(array $model, bool $liveFirst = true): array
    {
        for ($i = 0; $i < 4; $i++) {
            $before = $model;
            $this->tree->clearHidden($model);
            $this->unsure = $this->noResult = [];
            $live = $this->live($model);
            $this->defaults($model, $liveFirst ? $live : []);
            $this->tree->clearHidden($model);
            if ($model === $before) {
                break;
            }
        }

        return $model;
    }

    /**
     * 实时公式算一遍，直接写进数据。
     *
     * @return array<string, true> 算出来了的字段
     */
    public function live(array &$model): array
    {
        $done = [];
        for ($pass = 0; $pass < 8; $pass++) {
            $round = [];
            foreach ($this->tree->flat as $n) {
                if ($n->liveFormula === '' || isset($this->liveBlocked[$n->id])) {
                    continue;
                }
                if ($this->touchesComplex($n, $model)) {
                    $this->unsure[$n->id] = CannotCompute::COMPLEX;
                    $done[$n->id] = true; // 归实时公式管，默认值公式不再去算

                    continue;
                }
                $v = $this->liveValue($n, $model);
                if ($v === null) {
                    continue;
                }
                $done[$n->id] = true;
                $cur = $model[$n->id] ?? '';
                if ($cur !== $v) {
                    $round[$n->id] = $v;
                }
            }
            if ($round === []) {
                break;
            }
            $model = array_replace($model, $round);
        }

        return $done;
    }

    /** 一个实时公式的结果；算不了返回 null，有一项没填返回空文本 */
    public function liveValue(FieldNode $n, array $model): mixed
    {
        $labels = $this->liveLabels;
        $label = Js::trim($n->label);
        if (($labels[$label] ?? null) === $n->id) {
            // 公式里写了自己的标签时，指的是另一个同名字段
            unset($labels[$label]);
            foreach ($this->tree->flat as $o) {
                if ($o !== $n && Js::trim($o->label) === $label) {
                    $labels[$label] = $o->id;
                    break;
                }
            }
        }
        [$ok, $v] = LiveFormula::evaluate($n->liveFormula, $model, $labels);
        if (! $ok) {
            return null;
        }
        if ($v === null) {
            return '';
        }
        if ($n->type === 'number') {
            $v = is_float($v) ? $v : Js::numOf($v);

            return is_finite($v) ? $v : '';
        }

        return Js::str($v);
    }

    /** @param array<string, true> $skip 已经由实时公式给出结果的字段 */
    public function defaults(array &$model, array $skip = []): void
    {
        $this->allRows($model);
        foreach ($this->defaultOrder as $id) {
            if (isset($skip[$id])) {
                continue;
            }
            $v = $this->rootValue($this->tree->byId[$id], $model);
            if ($v !== null) {
                $model[$id] = $v;
            }
        }
        $this->allRows($model);
    }

    /** 一个主表默认值公式的结果；null = 没有结果，保持原值 */
    public function rootValue(FieldNode $n, array $model): mixed
    {
        unset($this->unsure[$n->id], $this->noResult[$n->id]);
        if ($n->defaultFormula === '') {
            return null;
        }
        if (FormulaText::hasSyntaxError($n->defaultFormula)) {
            return '';
        }
        if ($this->touchesComplex($n, $model)) {
            $this->unsure[$n->id] = CannotCompute::COMPLEX;

            return null;
        }
        try {
            $row = $this->evalRow($model, $n->id);
            $text = $this->expandSumIf($n->defaultFormula, $row, $model);
            $v = $this->compute($this->expandAggregates($text, $row, $model), $row, $n);
        } catch (CannotCompute $e) {
            $this->unsure[$n->id] = $e->reason;

            return null;
        }
        if ($v === null) {
            $this->noResult[$n->id] = true;
        }

        return $v;
    }

    private function allRows(array &$model): void
    {
        foreach ($this->rowOrder as $sfId => $columns) {
            $sf = $this->tree->byId[$sfId];
            if (! is_array($model[$sfId] ?? null) || $model[$sfId] === []) {
                continue;
            }
            $root = $this->evalRow($model, (string) $sfId);
            foreach ($model[$sfId] as $i => $row) {
                foreach ($columns as $cid) {
                    $v = $this->cellValue($sf, $this->tree->byId[$cid], $row, $root, (int) $i);
                    // 这一行一个依赖都没填：有旧值才清掉
                    if ($v !== null && ! ($this->blankRow && self::emptyOperand($row[$cid] ?? null))) {
                        $row[$cid] = $v;
                    }
                }
                $model[$sfId][$i] = $row;
            }
        }
    }

    /** 主表的取值环境，给子表的行用 @return array<string, mixed> */
    public function rowContext(FieldNode $subform, array $model): array
    {
        return $this->evalRow($model, $subform->id);
    }

    /** 子表一格的结果；null = 没有结果，保持原值。用到的值和上次一样就不再算 */
    public function cellValue(FieldNode $sf, FieldNode $col, array $row, array $root, int $index): mixed
    {
        $cell = $col->id.'#'.$index;
        $used = [];
        foreach ($this->dependencies[$col->id] ?? [] as $id) {
            $own = $this->tree->byId[$id]->subform === $sf;
            $used[] = $own && array_key_exists($id, $row) ? $row[$id] : ($root[$id] ?? Undef::It);
        }
        $last = $this->cells[$cell] ?? null;
        if ($last !== null && $last[0] === $used) {
            [, $v, $this->blankRow, $unsure, $none] = $last;
            unset($this->unsure[$cell], $this->noResult[$cell]);
            if ($unsure !== null) {
                $this->unsure[$cell] = $unsure;
            }
            if ($none) {
                $this->noResult[$cell] = true;
            }

            return $v;
        }
        $v = $this->computeCell($cell, $sf, $col, $row, $root);
        $this->cells[$cell] = [$used, $v, $this->blankRow, $this->unsure[$cell] ?? null, isset($this->noResult[$cell])];

        return $v;
    }

    private function computeCell(string $cell, FieldNode $sf, FieldNode $col, array $row, array $root): mixed
    {
        unset($this->unsure[$cell], $this->noResult[$cell]);
        $this->blankRow = false;
        if (FormulaText::hasSyntaxError($col->defaultFormula)) {
            return '';
        }
        $env = $root;
        $prefix = Js::trim($sf->label);
        foreach ($sf->children as $c) {
            if ($c === $col || ! array_key_exists($c->id, $row)) {
                continue;
            }
            $v = $row[$c->id];
            $env[$c->id] = $v;
            $label = Js::trim($c->label !== '' ? $c->label : $c->id);
            if ($label !== '') {
                $env[$label] = $v;
                $env[self::columnRef($prefix, $label, '-')] = $v;
                $env[self::columnRef($prefix, $label, '.')] = $v;
            }
        }
        $refs = FormulaText::refs($col->defaultFormula);
        $filled = $refs === [];
        foreach ($refs as $r) {
            $filled = $filled || ($r['label'] !== '' && ! self::emptyOperand($env[$r['label']] ?? null));
        }
        if (! $filled) {
            $this->blankRow = true;

            return '';
        }
        if ($this->touchesComplex($col, $root, $row)) {
            $this->unsure[$cell] = CannotCompute::COMPLEX;

            return null;
        }
        try {
            $v = $this->compute($col->defaultFormula, $env, $col);
        } catch (CannotCompute $e) {
            $this->unsure[$cell] = $e->reason;

            return null;
        }
        if ($v === null) {
            $this->noResult[$cell] = true;
        }

        return $v;
    }

    private static function columnRef(string $subform, string $column, string $join): string
    {
        return $subform === '' || $column === '' ? $column : $subform.$join.$column;
    }

    private static function emptyOperand(mixed $v): bool
    {
        return Js::nil($v) || $v === [] || (is_string($v) && Js::trim($v) === '') || (is_float($v) && is_nan($v));
    }

    /** @return array<string, mixed> */
    private function evalRow(array $model, string $excludeId): array
    {
        $row = $model;
        $skip = $this->tree->byId[$excludeId] ?? null;
        foreach ($this->context as $n) {
            // 子表的列也在可引用的字段里，但主表数据里没有以列 id 为键的值，等于跳过
            if ($n === $skip || $n->subform !== null && $n->subform === $skip || ! array_key_exists($n->id, $model)) {
                continue;
            }
            $label = Js::trim($n->label !== '' ? $n->label : $n->id);
            if ($label !== '') {
                $row[$label] = $model[$n->id];
            }
        }

        return $row;
    }

    /** 求值，再按字段类型整理；null = 没有结果 */
    private function compute(string $formula, array $row, FieldNode $n): mixed
    {
        if (Js::trim($formula) === '' || FormulaText::hasSyntaxError($formula)) {
            return null;
        }
        $v = $this->evaluate(Js::trim($formula), $row, $n->type === 'number' ? 'number' : 'string', $n->id);
        if (Js::nil($v)) {
            return null;
        }
        if (is_float($v) && is_finite($v) && floor($v) !== $v) {
            $v = (float) Js::toFixed($v, 10);
        }
        if ($n->type === 'checkbox' || $n->type === 'multi_select') {
            if (is_array($v)) {
                return array_map(Js::str(...), $v);
            }
            $parts = array_map(Js::trim(...), preg_split('/[,，]/u', Js::trim(Js::str($v))) ?: []);

            return array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
        }
        if ($n->type === 'number') {
            return is_string($v) || is_float($v) ? $v : '';
        }
        if ($n->type === 'date_range') {
            return is_array($v) ? $v : [];
        }

        return $v;
    }

    private function evaluate(string $formula, array $row, string $type, string $fieldId): mixed
    {
        [$text, $row] = $this->mask($formula, $row);
        $cell = new CellFormula($this->dates, $this->nowMs, $this->deadline, $this->random);
        $v = $cell->evaluate($text, $row, $type);
        if ($cell->usedNow) {
            $this->timed[$fieldId] = true;
        }

        return $v;
    }

    /** 标签里带运算符、括号的引用先换成安全的代号 @return array{0: string, 1: array<string, mixed>} */
    private function mask(string $text, array $row): array
    {
        $tokens = [];
        $masked = FormulaText::rewriteRefs($text, static function (array $r, string $raw) use (&$tokens, $row): string {
            if ($r['kind'] !== 'bracket' || preg_match(self::UNSAFE, $r['label']) !== 1) {
                return $raw;
            }
            if (! isset($tokens[$r['label']])) {
                $i = count($tokens);
                while (array_key_exists('__DVFREF'.$i.'__', $row)) {
                    $i++;
                }
                $tokens[$r['label']] = '__DVFREF'.$i.'__';
            }

            return '['.$tokens[$r['label']].']';
        });
        foreach ($tokens as $label => $token) {
            $row[$token] = array_key_exists($label, $row) ? $row[$label] : Undef::It;
        }

        return [$masked, $row];
    }

    /** 整段文字就是一个 [引用] 时返回里面的标签 */
    private static function loneRef(string $text): string
    {
        $r = FormulaText::refs($text)[0] ?? null;

        return $r !== null && $r['kind'] === 'bracket' && $r['start'] === 0 && $r['end'] === strlen($text) ? $r['label'] : '';
    }

    /** @return list<string> */
    private static function args(string $inner): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $atoms = array_column(FormulaText::atoms($inner), 'end', 'start');
        $n = strlen($inner);
        for ($i = 0; $i < $n; $i++) {
            $c = $inner[$i];
            if (isset($atoms[$i])) {
                $buf .= substr($inner, $i, $atoms[$i] - $i);
                $i = $atoms[$i] - 1;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = Js::trim($buf);
                $buf = '';
            } else {
                $depth += $c === '(' ? 1 : ($c === ')' ? -1 : 0);
                $buf .= $c;
            }
        }
        if (Js::trim($buf) !== '' || $parts !== []) {
            $parts[] = Js::trim($buf);
        }

        return $parts;
    }

    /** 子表的列能用哪些标签引用：标签 => [子表, 列]，先到先得 @return array<string, array{0: FieldNode, 1: FieldNode}> */
    private function columnLabels(): array
    {
        static $cache = null;
        $cache ??= new \WeakMap;
        if (isset($cache[$this])) {
            return $cache[$this];
        }
        $out = [];
        foreach ($this->tree->subforms as $sf) {
            foreach ($sf->children as $c) {
                $label = Js::trim($c->label);
                $prefix = Js::trim($sf->label);
                foreach ([self::columnRef($prefix, $label, '-'), self::columnRef($prefix, $label, '.'), $label, $c->id] as $key) {
                    if ($key !== '' && ! isset($out[$key])) {
                        $out[$key] = [$sf, $c];
                    }
                }
            }
        }

        return $cache[$this] = $out;
    }

    /** SUM([子表-列]) 一类：把引用换成这一列的全部数字 */
    private function expandAggregates(string $text, array $row, array $model): string
    {
        $labels = $this->columnLabels();
        if ($labels === [] || preg_match('/SUM|AVERAGE|PRODUCT|MAX|MIN|COUNT|LARGE|SMALL/i', $text) !== 1) {
            return $text;
        }
        $syntax = $text;
        foreach (FormulaText::atoms($text) as $a) {
            $syntax = substr_replace($syntax, str_repeat('~', $a['end'] - $a['start']), $a['start'], $a['end'] - $a['start']);
        }
        preg_match_all('/\b(SUM|AVERAGE|PRODUCT|MAX|MIN|COUNT|LARGE|SMALL)\s*\(([^()]*)\)/i', $syntax, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $out = '';
        $at = 0;
        foreach ($calls as $m) {
            $end = $m[0][1] + strlen($m[0][0]);
            $args = [];
            $expanded = false;
            foreach (self::args(substr($text, $m[2][1], strlen($m[2][0]))) as $arg) {
                $ref = self::loneRef($arg);
                if ($ref !== '' && isset($labels[$ref]) && ! array_key_exists($ref, $row)) {
                    [$sf, $c] = $labels[$ref];
                    foreach ((array) ($model[$sf->id] ?? []) as $line) {
                        $v = $line[$c->id] ?? null;
                        $num = self::emptyOperand($v) ? NAN : Js::numOf($v);
                        if (is_finite($num)) {
                            $args[] = Js::numStr($num);
                        }
                    }
                    $expanded = true;
                } elseif ($arg !== '') {
                    $args[] = $arg;
                }
            }
            if ($expanded) {
                $out .= substr($text, $at, $m[0][1] - $at).$m[1][0].'('.implode(',', $args).')';
                $at = $end;
            }
        }

        return $out.substr($text, $at);
    }

    /** SUMIF([子表-列], 条件, 求和)：逐行算好换成一个数 */
    private function expandSumIf(string $text, array $row, array $model): string
    {
        $labels = $this->columnLabels();
        if ($labels === [] || stripos($text, 'SUMIF') === false) {
            return $text;
        }
        $out = '';
        $atoms = array_column(FormulaText::atoms($text), 'end', 'start');
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            if (isset($atoms[$i])) {
                $out .= substr($text, $i, $atoms[$i] - $i);
                $i = $atoms[$i] - 1;
            } elseif (substr_compare($text, 'SUMIF', $i, 5, true) === 0 && ($i === 0 || preg_match('/[A-Za-z0-9_]/', $text[$i - 1]) !== 1)
                && preg_match('/\G['.Js::WS.']*\(/u', $text, $m, 0, $i + 5) === 1) {
                $open = $i + 5 + strlen($m[0]) - 1;
                $close = self::matchingParen($text, $open, $atoms);
                if ($close < 0) {
                    return $out.substr($text, $i);
                }
                $out .= $this->reduceSumIf(substr($text, $i, $close + 1 - $i), substr($text, $open + 1, $close - $open - 1), $labels, $row, $model);
                $i = $close;
            } else {
                $out .= $text[$i];
            }
        }

        return $out;
    }

    private static function matchingParen(string $text, int $open, array $atoms): int
    {
        $depth = 0;
        $n = strlen($text);
        for ($i = $open; $i < $n; $i++) {
            if (isset($atoms[$i])) {
                $i = $atoms[$i] - 1;
            } elseif ($text[$i] === '(') {
                $depth++;
            } elseif ($text[$i] === ')' && --$depth === 0) {
                return $i;
            }
        }

        return -1;
    }

    private function reduceSumIf(string $call, string $inner, array $labels, array $row, array $model): string
    {
        $args = self::args($inner);
        $ref = count($args) < 3 ? '' : self::loneRef($args[0]);
        if ($ref === '' || array_key_exists($ref, $row) || ! isset($labels[$ref])) {
            return $call;
        }
        [$sf, $col] = $labels[$ref];
        $prefix = Js::trim($sf->label);
        $total = 0.0;
        foreach ((array) ($model[$sf->id] ?? []) as $line) {
            if (self::emptyOperand($line[$col->id] ?? null)) {
                continue;
            }
            $env = $row;
            foreach ($sf->children as $c) {
                $v = array_key_exists($c->id, $line) ? $line[$c->id] : Undef::It;
                $label = Js::trim($c->label);
                $env[$c->id] = $v;
                if ($label !== '') {
                    $env[$label] = $v;
                    $env[self::columnRef($prefix, $label, '-')] = $v;
                    $env[self::columnRef($prefix, $label, '.')] = $v;
                }
            }
            $v = Js::numOf($this->evaluate($call, $env, 'number', $col->id));
            $total += is_finite($v) ? $v : 0.0;
        }
        if (! is_finite($total)) {
            return '(0)';
        }

        return '('.Js::numStr(floor($total) === $total ? $total : (float) Js::toFixed($total, 10)).')';
    }
}
