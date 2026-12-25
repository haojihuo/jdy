<?php

namespace App\Jdy2Formula;

use Illuminate\Support\Facades\Log;

/**
 * 审批人改了字段以后，把用到它的公式由服务端重算，和这次改动一起存。
 *
 * 审批人多半没有「合计」这类结果字段的权限，页面算好了也交不上来；不重算就会存下新数量、旧合计。
 * 规则和电脑端编辑页一样（form-designer/modules/runtime/utils/edit-formulas.ts）：
 *   - 只重算直接或间接用到「这次真的变了的值」的公式，按依赖先后一个一个算，别的公式当普通值，不顺手改历史值；
 *   - 循环引用、写错的公式不算；算出「没有结果」的保持原值。
 * 和页面不同的只有一处：用到对本人隐藏的字段的公式，页面算不准，这里有真值，照算。
 *
 * 服务端没把握和页面算得一样的（选择数据、成员、附件一类字段参与计算，随机数，不规范的日期，算太久……），
 * 以及要到别的表里查的「数据联动」，保持原值并写日志，绝不写一个没把握的值。
 *
 * 页面交上来的公式值：服务端算得了的不采信，一律用自己算的；没有用到变动的，恢复成库里的值。
 * 算不了的，本人对那个字段有编辑权限才沿用页面的值（没有权限的在授权裁剪时已经去掉）。
 */
final class FormulaRefresh
{
    private readonly FieldTree $tree;

    private readonly FormulaRuntime $rt;

    /** @var list<string> 公式字段，按依赖先后 */
    private array $plan = [];

    /** 没有重算、保持原值的：字段 id => 原因 @var array<string, string> */
    public array $skipped = [];

    /** 有没有哪个公式用到了这次变了的值 */
    public bool $touched = false;

    /** 重算后值变了的字段 id @var array<string, true> */
    public array $changed = [];

    /** 页面编辑时不会重算、因而也不该变的公式（固定值、当前时间） @var list<string> */
    private array $fixed = [];

    /**
     * @param  array<int, mixed>  $schema
     * @param  list<string>  $never  这几个公式字段，服务端算不了也不认页面的值（跨表加减的数量用）
     */
    public function __construct(array $schema, string $zone, float $nowMs, float $budget, private readonly array $never = [])
    {
        // 配了「公式编辑」的字段只认那一个公式；同时留着的旧「实时公式」页面编辑时不算
        foreach ($schema as $i => $f) {
            $ss = is_array($f) && is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
            if (($ss['defaultMode'] ?? '') === 'formula' && is_scalar($ss['defaultFormulaText'] ?? null) && Js::trim((string) $ss['defaultFormulaText']) !== '') {
                unset($schema[$i]['specialSettings']['formulaText']);
            }
        }
        $this->tree = new FieldTree($schema);
        $this->rt = new FormulaRuntime($this->tree, new JsDate($zone), $nowMs, hrtime(true) / 1e9 + $budget);
        $targets = [];
        foreach ($this->tree->flat as $n) {
            $n->isFormula() && $targets[$n->id] = true;
        }
        foreach ($this->tree->subforms as $sf) {
            foreach ($sf->children as $c) {
                $c->mode === 'formula' && $c->defaultFormula !== '' && $targets[$c->id] = true;
            }
        }
        if ($targets !== []) {
            $this->bareColumns($targets);
            [$ordered, $blocked] = FormulaText::order($this->rt->dependencies);
            // 主表里没用到任何字段的公式（固定值、当前时间）只在新建时算
            $this->plan = array_values(array_filter(array_map('strval', $ordered), fn (string $id): bool => isset($targets[$id]) && ($this->tree->byId[$id]->subform !== null || ($this->rt->dependencies[$id] ?? []) !== [])));
            $this->fixed = array_values(array_filter(array_map('strval', $ordered), fn (string $id): bool => isset($targets[$id]) && ! in_array($id, $this->plan, true)));
            $this->cyclic = array_map('strval', array_keys(array_intersect_key($blocked, $targets)));
        }
    }

    /** @var list<string> */
    private array $cyclic = [];

    /** 主表公式里直接写列名（没带「明细-」）的：页面认成那一整列，依赖关系里补上 @param array<string, true> $targets */
    private function bareColumns(array $targets): void
    {
        foreach (array_keys($targets) as $id) {
            $n = $this->tree->byId[$id];
            if ($n->subform !== null || $n->mode !== 'formula') {
                continue;
            }
            foreach (FormulaText::refs($n->defaultFormula) as $ref) {
                $is = static fn (FieldNode $f): bool => $f->id === $ref['label'] || Js::trim($f->label) === $ref['label'];
                foreach (array_filter($this->tree->flat, $is) === [] ? $this->tree->subforms : [] as $sf) {
                    if (($hit = array_values(array_filter($sf->children, $is))) !== []) {
                        $this->rt->dependencies[$id] = array_values(array_unique(array_merge($this->rt->dependencies[$id] ?? [], [$hit[0]->id])));
                        break;
                    }
                }
            }
        }
    }

    /**
     * 审批人保存后要同步给审批的公式字段：全部带上，审批那边只更新和单子不一样的。
     * 不能只带这次重算的：上一次存上了、同步没成，再点一次时单子已经是新值，这次什么都没重算，审批里却还是旧的。
     *
     * @return list<string>
     */
    public static function fields(array $schema): array
    {
        if (config('jdy2_formula.approver_refresh', true) === false) {
            return [];
        }
        $out = [];
        foreach ((new FieldTree($schema))->byId as $n) {
            if ($n->isFormula() || ($n->mode === 'formula' && $n->defaultFormula !== '')) {
                $out[] = (string) $n->id;
            }
        }

        return $out;
    }

    public function idle(): bool
    {
        return $this->plan === [] && $this->cyclic === [] && ! array_filter($this->tree->byId, static fn (FieldNode $n): bool => $n->mode === 'linkage');
    }

    /**
     * 入口：审批人保存、校验规则之前调用。出错时保持原样并记日志，和不重算一样，不能因此存不了单子。
     *
     * @param  array<string, mixed>  $storedRoot
     * @param  callable(): array<string|int, mixed>  $storedSubforms
     * @param  array<string, mixed>|null  $root  这次要存的（已经按授权裁过）
     * @param  array<string|int, mixed>|null  $subforms
     * @param  array{system?: int, column?: int, user?: int, instance?: string, editable?: list<string>}  $ctx
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null, 2: bool, 3: list<string>, 4: list<string>}
     *                                                                                                                        2：是不是照着读到的明细算的（是的话，写主单时要保证明细没变）；
     *                                                                                                                        3：由服务端说了算的公式字段（不用和「改之前看到的值」比）；4：该重算、但算不了又没有权限交值，停在原值的
     */
    public static function run(int $companyId, array $schema, array $storedRoot, callable $storedSubforms, ?array $root, ?array $subforms, array $ctx = []): array
    {
        if (($root === null || $root === []) && ($subforms === null || $subforms === []) || config('jdy2_formula.approver_refresh', true) === false) {
            return [$root, $subforms, false, [], []];
        }
        $log = ['op' => 'approver_refresh', 'company' => $companyId, 'system' => (int) ($ctx['system'] ?? 0), 'column' => (int) ($ctx['column'] ?? 0),
            'user' => (int) ($ctx['user'] ?? 0), 'instance' => (string) ($ctx['instance'] ?? '')];
        try {
            $t = hrtime(true);
            $me = new self($schema, (string) config('jdy2_formula.timezone', 'Asia/Shanghai') ?: 'Asia/Shanghai', microtime(true) * 1000, max(0.2, (float) config('jdy2_formula.budget_seconds', 3)));
            if ($me->idle()) {
                return [$root, $subforms, false, [], []];
            }
            $lines = $me->tree->subforms === [] ? [] : $storedSubforms();
            $sent = $root ?? [];
            [$root, $subforms] = $me->apply($storedRoot, $lines, $root, $subforms);
            if ($me->changed !== [] || $me->skipped !== []) {
                FormulaLog::write($log + ['refreshed' => array_map('strval', array_keys($me->changed)), 'kept' => $me->skipped, 'ms' => round((hrtime(true) - $t) / 1e6, 1)]);
            }

            return [$root, $subforms, $me->touched && $me->tree->subforms !== [], array_values(array_diff(array_merge($me->plan, $me->fixed), array_map('strval', array_keys($me->skipped)))),
                $me->kept($sent, array_map('strval', $ctx['editable'] ?? []))];
        } catch (\Throwable $e) {
            Log::error('jdy2.formula_refresh.failed', ['company_id' => $companyId, 'instance_id' => $log['instance'], 'error' => get_class($e).': '.$e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
            FormulaLog::write($log + ['error' => get_class($e)]);

            return [$root, $subforms, false, [], []];
        }
    }

    /** @param list<string> $editable @return list<string> */
    private function kept(array $sent, array $editable): array
    {
        return array_values(array_filter(array_map('strval', array_keys(array_diff($this->skipped, ['no_result']))), function (string $id) use ($sent, $editable): bool {
            $n = $this->tree->byId[$id];

            return $n->subform === null ? FieldTree::keyIn($n, $sent) === null : ! in_array($id, $editable, true) && ! in_array($n->subform->id, $editable, true);
        }));
    }

    /** @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null} */
    public function apply(array $storedRoot, array $storedSubforms, ?array $root, ?array $subforms): array
    {
        $old = $this->tree->model($storedRoot, $storedSubforms);
        $new = $this->tree->model($root ?? [], $subforms ?? []);
        foreach ($this->tree->subforms as $sf) {
            if (FieldTree::keyIn($sf, $subforms ?? []) === null) {
                unset($new[$sf->id]);
            }
        }
        $full = array_replace($old, $new);
        $from = [];
        foreach ($this->tree->subforms as $sf) {
            $from[$sf->id] = array_key_exists($sf->id, $new) ? $this->match($sf, $old[$sf->id] ?? [], $new[$sf->id]) : array_keys($old[$sf->id] ?? []);
        }
        $was = $this->shown($old);
        $hiddenBefore = $this->hidden($old);
        // 现在不显示、也没存过值的公式：不写进单子，但别的公式用得到它，先算好放在一边
        $aside = [];
        foreach ($this->plan as $id) {
            $n = $this->tree->byId[$id];
            if ($n->subform === null && isset($hiddenBefore[$id]) && self::text($n, $old[$id] ?? null) === '') {
                [$ok, $v] = $this->compute($n, '', $was);
                if ($ok) {
                    $was[$id] = $aside[$id][''] = $v;
                }
            }
        }
        $this->distrust($full, $old, $from);
        $given = $full;
        /** @var array<string, array<int|string, true>> $done 改过的格：字段 id => [行号 或 ''] */
        $done = [];
        for ($pass = 0; $pass < 8; $pass++) {
            $before = $full;
            $this->skipped = array_fill_keys(array_filter($this->cyclic, fn (string $id): bool => $this->dirtyAnywhere($id, $was, $this->shown($full, $old, $from, $aside), $from)), 'cycle');
            foreach ($this->plan as $id) {
                $n = $this->tree->byId[$id];
                $now = $this->shown($full, $old, $from, $aside);
                $hidden = $this->hidden($full);
                if ($n->subform === null) {
                    $cells = ['' => [$this->rootDirty($id, $was, $now) || (isset($hiddenBefore[$id]) && ! isset($hidden[$id]) && self::text($n, $given[$id] ?? null) === ''), isset($hidden[$id])]];
                } else {
                    $cells = [];
                    foreach (array_keys($now[$n->subform->id] ?? []) as $i) {
                        $o = $from[$n->subform->id][$i] ?? null;
                        $cells[$i] = [$o === null || $this->foreign($n, $given[$n->subform->id][$i][$id] ?? null, $old[$n->subform->id][$o][$id] ?? null, $i !== $o) || $this->rowDirty($n, $was, $now, $o, $i) || (isset($hiddenBefore[$id.'#'.$o]) && ! isset($hidden[$id.'#'.$i]) && self::text($n, $given[$n->subform->id][$i][$id] ?? null) === ''), isset($hidden[$id.'#'.$i])];
                    }
                }
                foreach ($cells as $i => [$dirty, $isHidden]) {
                    $cur = $i === '' ? ($full[$id] ?? null) : ($full[$n->subform->id][$i][$id] ?? null);
                    if (! $dirty) {
                        if (isset($done[$id][$i])) { // 转了一圈又变回原样
                            $this->set($full, $n, $i, $i === '' ? ($given[$id] ?? null) : ($given[$n->subform->id][$i][$id] ?? null));
                            unset($done[$id][$i]);
                        }

                        continue;
                    }
                    $this->touched = true;
                    [$ok, $v] = $this->compute($n, $i, $now);
                    if ($isHidden && self::text($n, $cur) === '') {
                        if ($ok) {
                            $aside[$id][$i] = $v; // 同上，不写进单子
                        }

                        continue;
                    }
                    if ($ok && self::text($n, $v) !== self::text($n, $cur)) {
                        $this->set($full, $n, $i, $v);
                        $done[$id][$i] = true;
                    }
                }
            }
            if ($full === $before) {
                break;
            }
        }
        $this->linkages($was, $this->shown($full, $old, $from, $aside), $from, $old, $full);

        foreach ($this->reverted as $id => $cells) { // 换回去的也要写进这次要存的数据
            $done[$id] = ($done[$id] ?? []) + $cells;
        }

        return $this->write(array_filter($done), $full, $storedSubforms, $storedRoot, $root, $subforms);
    }

    /** 页面交来的公式值先换回库里的，再看要不要重算；服务端算不了的才留着页面的。写错的、循环引用的页面也不会算，同样换回去 */
    private function distrust(array &$full, array $old, array $from): void
    {
        $sent = $full;
        $now = null;
        $still = array_merge($this->fixed, $this->cyclic, array_intersect($this->plan, $this->never));   // 页面上改什么它们都不会变
        foreach (array_unique(array_merge($this->plan, $still)) as $id) {
            $n = $this->tree->byId[$id];
            foreach ($n->subform === null ? ['' => ''] : ($from[$n->subform->id] ?? []) as $i => $o) {
                if ($o === null) {
                    continue;   // 新加的行一定会重算
                }
                [$v, $stored] = $i === '' ? [$sent[$id] ?? null, $old[$id] ?? null] : [$sent[$n->subform->id][$i][$id] ?? null, $old[$n->subform->id][$o][$id] ?? null];
                if (self::text($n, $v) === self::text($n, $stored)) {
                    continue;
                }
                $now ??= $this->shown($sent, $old, $from);
                $skipped = $this->skipped;
                $this->skipped = [];
                $ok = in_array($id, $still, true) || $this->compute($n, $i, $now)[0] || in_array($this->skipped[$id], ['no_result', 'syntax'], true);
                $this->skipped = $skipped;
                if ($ok) {
                    $this->set($full, $n, $i, $stored);
                    $this->reverted[$id][$i] = true;
                }
            }
        }
    }

    /** 页面交了、被换回库里的值的格 @var array<string, array<int|string, true>> */
    private array $reverted = [];

    private function set(array &$model, FieldNode $n, int|string $i, mixed $v): void
    {
        if ($i === '') {
            $model[$n->id] = $v;
        } else {
            $model[$n->subform->id][$i][$n->id] = $v;
        }
    }

    /** 算一格；第一项 false = 保持原值 @return array{0: bool, 1: mixed} */
    private function compute(FieldNode $n, int|string $i, array $now): array
    {
        $id = $n->id;
        foreach ($this->rt->dependencies[$id] ?? [] as $d) {
            if (isset($this->skipped[$d]) && $this->skipped[$d] !== 'no_result') {
                $this->skipped[$id] = 'depends';

                return [false, null];
            }
        }
        if ($n->mode === 'formula' ? FormulaText::hasSyntaxError($n->defaultFormula) : false) {
            $this->skipped[$id] = 'syntax';

            return [false, null];
        }
        if ($i !== '') {
            $sf = $n->subform;
            $v = $this->rt->cellValue($sf, $n, $now[$sf->id][$i], $this->rt->rowContext($sf, $now), (int) $i);
            $why = $this->rt->unsure[$id.'#'.$i] ?? null;
        } elseif ($n->mode === 'formula') {
            $v = $this->rt->rootValue($n, $now);
            $why = $this->rt->unsure[$id] ?? null;
        } else {
            $copy = $now;
            unset($this->rt->unsure[$id]);
            $this->rt->live($copy);
            $why = $this->rt->unsure[$id] ?? null;
            $v = $why === null ? $this->rt->liveValue($n, $now) : null;
        }
        if ($why !== null || $v === null) {
            $this->skipped[$id] = $why ?? 'no_result';

            return [false, null];
        }

        return [true, $v];
    }

    /** 页面上看得见的数据：关联隐藏的字段清空；设计器设为不可见的、隐藏着的公式，别的公式仍用得到它们的值 */
    private function shown(array $model, ?array $old = null, array $from = [], array $aside = []): array
    {
        $out = $model;
        $this->tree->clearHidden($out);
        $keep = fn (FieldNode $n): bool => in_array($n->id, $this->plan, true) || ! $n->shown();
        foreach ($this->tree->flat as $n) {
            if (array_key_exists($n->id, $model) && $keep($n)) {
                $out[$n->id] = $model[$n->id];
            }
        }
        foreach ($this->tree->subforms as $sf) {
            if (! $sf->shown() && isset($model[$sf->id])) {
                $out[$sf->id] = $model[$sf->id];

                continue;
            }
            foreach (array_keys($out[$sf->id] ?? []) as $i) {
                foreach ($sf->children as $c) {
                    if (array_key_exists($c->id, $model[$sf->id][$i]) && $keep($c)) {
                        $out[$sf->id][$i][$c->id] = $model[$sf->id][$i][$c->id];
                    }
                }
            }
        }
        // 空有几种，公式里拿空去比较时结果不同：打开时就空着的照原样，填过又清掉的是空文本，关联隐藏的整个没有
        $blank = static function (array &$values, array $nodes, array $before, array $full): void {
            foreach ($nodes as $n) {
                if (! array_key_exists($n->id, $values) && array_key_exists($n->id, $full)) {
                    continue;
                }
                if (in_array($values[$n->id] ?? null, [null, '', []], true) && ! in_array($n->type, ['subform', 'tabs', 'divider', 'query'], true)) {
                    $v = $before[$n->id] ?? null;
                    $values[$n->id] = in_array($n->type, ['checkbox', 'multi_select'], true) ? [] : (self::text($n, $v) === '' && ! is_array($v) ? $v : '');
                }
            }
        };
        $old ??= $model;
        $blank($out, $this->tree->flat, $old, $model);
        foreach ($this->tree->subforms as $sf) {
            foreach (array_keys($out[$sf->id] ?? []) as $i) {
                $blank($out[$sf->id][$i], $sf->children, $old[$sf->id][$from[$sf->id][$i] ?? $i] ?? [], $model[$sf->id][$i] ?? []);
            }
        }
        foreach ($aside as $id => $cells) {
            $n = $this->tree->byId[$id];
            foreach ($cells as $i => $v) {
                if (self::text($n, $i === '' ? ($model[$id] ?? null) : ($model[$n->subform->id][$i][$id] ?? null)) === '') {
                    $this->set($out, $n, $i, $v);
                }
            }
        }

        return $out;
    }

    /** 现在不显示的公式格：主表 id、子表 id#行号 @return array<string, true> */
    private function hidden(array $model): array
    {
        foreach ($this->plan as $id) {
            $n = $this->tree->byId[$id];
            if ($n->subform === null) {
                $model[$id] ??= '';
            } else {
                foreach (array_keys($model[$n->subform->id] ?? []) as $i) {
                    $model[$n->subform->id][$i][$id] ??= '';
                }
            }
        }
        $rows = array_map(static fn (FieldNode $sf): array => array_keys($model[$sf->id] ?? []), array_column($this->tree->subforms, null, 'id'));
        $gone = $this->tree->clearHidden($model);
        $out = [];
        foreach ($this->plan as $id) {
            $n = $this->tree->byId[$id];
            if ($n->subform === null) {
                isset($gone[$id]) && $out[$id] = true;

                continue;
            }
            foreach ($rows[$n->subform->id] as $i) {
                array_key_exists($id, $model[$n->subform->id][$i] ?? []) || $out[$id.'#'.$i] = true;
            }
        }

        return $out;
    }

    private function rootDirty(string $id, array $was, array $now): bool
    {
        foreach ($this->rt->dependencies[$id] ?? [] as $d) {
            if ($d !== $id && $this->differs($this->tree->byId[$d], $was, $now)) {
                return true;
            }
        }

        return false;
    }

    private function differs(FieldNode $n, array $was, array $now): bool
    {
        if ($n->type === 'subform') {
            foreach ($n->children as $c) {
                if ($this->differs($c, $was, $now)) {
                    return true;
                }
            }

            return count($was[$n->id] ?? []) !== count($now[$n->id] ?? []);
        }
        if ($n->subform === null) {
            return self::text($n, $was[$n->id] ?? null) !== self::text($n, $now[$n->id] ?? null);
        }
        // 整列：空着的行不算，加一行空行不影响合计
        $list = static fn (array $m): array => array_values(array_filter(array_map(static fn (array $r): string => self::text($n, $r[$n->id] ?? null), $m[$n->subform->id] ?? []), static fn (string $s): bool => $s !== ''));

        return $list($was) !== $list($now);
    }

    private function rowDirty(FieldNode $n, array $was, array $now, int $o, int $i): bool
    {
        $sf = $n->subform;
        foreach ($this->rt->dependencies[$n->id] ?? [] as $d) {
            $dep = $this->tree->byId[$d];
            if ($d === $n->id) {
                continue;
            }
            if ($dep->subform === $sf ? self::text($dep, $was[$sf->id][$o][$d] ?? null) !== self::text($dep, $now[$sf->id][$i][$d] ?? null) : $this->differs($dep, $was, $now)) {
                return true;
            }
        }

        return false;
    }

    /** 这一格带着的不是认出来的那一行的值：空着，或者行号错开后认成了另一行 */
    private function foreign(FieldNode $n, mixed $given, mixed $old, bool $moved): bool
    {
        [$a, $b] = [self::text($n, $given), self::text($n, $old)];

        return $a !== $b && ($a === '' || $moved);
    }

    private function dirtyAnywhere(string $id, array $was, array $now, array $from): bool
    {
        $n = $this->tree->byId[$id];
        if ($n->subform === null) {
            return $this->rootDirty($id, $was, $now);
        }
        foreach (array_keys($now[$n->subform->id] ?? []) as $i) {
            $o = $from[$n->subform->id][$i] ?? null;
            if ($o === null || $this->rowDirty($n, $was, $now, $o, $i)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 明细行没有编号：认出每一行原来是哪一行。先看同一行号、再找填的内容完全一样的（插行、删行后行号会错开），
     * 行数没变的按行号算改动，再剩下的挑最像的，都不像的算新加的行。
     *
     * @return array<int, int|null>
     */
    private function match(FieldNode $sf, array $old, array $new): array
    {
        $print = static function (array $row) use ($sf): string {
            $out = [];
            foreach ($sf->children as $c) {
                $c->isFormula() || $out[] = self::text($c, $row[$c->id] ?? null);
            }

            return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        };
        $left = array_map($print, $old);
        $out = array_fill_keys(array_keys($new), null);
        $prints = array_map($print, $new);
        foreach ($prints as $i => $p) {
            if (($left[$i] ?? null) === $p) {
                $out[$i] = $i;
                unset($left[$i]);
            }
        }
        foreach ($prints as $i => $p) {
            if ($out[$i] === null && ($at = array_search($p, $left, true)) !== false) {
                $out[$i] = $at;
                unset($left[$at]);
            }
        }
        foreach (count($old) === count($new) ? $out : [] as $i => $o) {
            if ($o === null && isset($left[$i])) {
                $out[$i] = $i;
                unset($left[$i]);
            }
        }
        // 又删行又改行：剩下的里面挑填的内容最像的。认错也不要紧：公式用到的值不一样照样重算
        foreach ($out as $i => $o) {
            $best = 0;
            $at = null;
            foreach ($o === null ? array_keys($left) : [] as $k) {
                $score = 0;
                foreach ($sf->children as $c) { // 公式的值只用来在一样像的里面挑
                    $score += ($t = self::text($c, $new[$i][$c->id] ?? null)) !== '' && $t === self::text($c, $old[$k][$c->id] ?? null) ? ($c->isFormula() ? 0.01 : 1) : 0;
                }
                if ($score > $best) {
                    [$best, $at] = [$score, $k];
                }
            }
            if ($at !== null) {
                $out[$i] = $at;
                unset($left[$at]);
            }
        }
        foreach ($out as $i => $o) { // 一点都不像：按行号；只删没加的，剩下的一定是原来的某一行
            $at = $o !== null ? null : (isset($left[$i]) ? $i : (count($new) <= count($old) ? array_key_first($left) : null));
            if ($at !== null) {
                $out[$i] = $at;
                unset($left[$at]);
            }
        }

        return $out;
    }

    /** 「数据联动」要到别的表里查：条件用到的值变了、审批人又没有交新值的，保持原值，记下来 */
    private function linkages(array $was, array $now, array $from, array $old, array $full): void
    {
        foreach ($this->tree->byId as $id => $n) {
            if ($n->mode !== 'linkage') {
                continue;
            }
            foreach ((array) ($n->settings['defaultLinkage']['filters'] ?? []) as $filter) {
                $d = is_array($filter) && ($filter['valueType'] ?? '') === 'form_field' ? ($this->tree->byId[(string) ($filter['targetFieldId'] ?? '')] ?? null) : null;
                if ($d === null || ! $this->differs($d, $was, $now)) {
                    continue;
                }
                if ($n->subform === null ? self::text($n, $old[$id] ?? null) === self::text($n, $full[$id] ?? null)
                    : array_filter(array_keys($full[$n->subform->id] ?? []), fn (int $i): bool => ($o = $from[$n->subform->id][$i] ?? null) !== null
                        && self::text($n, $old[$n->subform->id][$o][$id] ?? null) === self::text($n, $full[$n->subform->id][$i][$id] ?? null)) !== []) {
                    $this->skipped[(string) $id] = 'linkage';
                }
            }
        }
    }

    /** 把算出来的写回要存的数据 @param array<string, array<int|string, true>> $done */
    private function write(array $done, array $full, array $storedSubforms, array $storedRoot, ?array $root, ?array $subforms): array
    {
        foreach ($done as $id => $cells) {
            $n = $this->tree->byId[$id];
            $this->changed[$id] = true;
            if ($n->subform === null) {
                $key = FieldTree::keyIn($n, $root ?? []) ?? FieldTree::keyIn($n, $storedRoot) ?? $n->keys[0];
                $root[$key] = ValueMatch::stored($n, $full[$id]);

                continue;
            }
            $sf = $n->subform;
            $key = FieldTree::keyIn($sf, $subforms ?? []);
            if ($key === null) {
                $key = FieldTree::keyIn($sf, $storedSubforms);
                $subforms[$key] = array_values(array_filter($storedSubforms[$key], 'is_array'));
            }
            $at = array_keys(array_filter($subforms[$key], 'is_array'));
            foreach (array_keys($cells) as $i) {
                $row = $subforms[$key][$at[$i]];
                $subforms[$key][$at[$i]][FieldTree::keyIn($n, $row) ?? $n->keys[0]] = ValueMatch::stored($n, $full[$sf->id][$i][$id]);
            }
        }

        return [$root, $subforms];
    }

    /** 比较用：5、'5'、'5.00' 算同一个数，各种空算同一个空；超过 15 位的数按原文比 */
    private static function text(FieldNode $n, mixed $v): string
    {
        if (Js::nil($v) || $v === [] || (is_string($v) && Js::trim($v) === '')) {
            return '';
        }
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $s = Js::trim(Js::str($v));
        if ($n->type === 'number' && strlen($s) <= 15 && is_finite($x = Js::numOf($s))) {
            return Js::str($x + 0.0);
        }

        return $n->type === 'number' ? $s : Js::str($v);
    }
}
