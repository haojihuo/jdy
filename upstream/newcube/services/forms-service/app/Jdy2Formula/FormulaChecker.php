<?php

namespace App\Jdy2Formula;

/**
 * 拿服务端算的结果核对提交的公式字段。只算和比，不读写数据库，不管开关。
 *
 * 电脑端的「空」有两种（从来没填过、填了又清掉），公式里 [字段]="" 这类写法结果不同，提交上来却都是空，
 * 数字字段里的 0 也有两种（刚录入的是文本「0」，打开旧单子得到的是数字 0），和 "" 比较时结果不同。
 * 几种都算一遍，对上一种就认。同时有两种公式写法的旧字段，两套程序的结果也都认。
 */
final class FormulaChecker
{
    private readonly FieldTree $tree;

    private readonly JsDate $dates;

    private readonly float $deadline;

    /** @var list<FieldNode> */
    private array $rootTargets = [];

    /** @var array<string, list<FieldNode>> 子表 id => 公式列 */
    private array $columnTargets = [];

    private bool $bothKinds = false;

    /** 每一种「两可」影响到哪些字段：空、0、两套公式。不受影响的字段只算一种情形 @var array<string, array<string, true>> */
    private array $swayed = [];

    /** 要算哪几种情形：[空的是填了又清掉, 0 是文本, 实时公式优先] @var list<array{0: bool, 1: bool, 2: bool}> */
    private array $combos = [];

    /** @var array<string, list<string>>|null */
    private ?array $graph = null;

    /** @var list<array{0: array<string, mixed>, 1: FormulaRuntime, 2: array<string, true>}> 结果、算的过程、用到当前时间的字段 */
    private array $variants = [];

    /** 另外几种情形的结果，同一次核对里只算一遍 @var array<string, array<string, mixed>> */
    private array $extra = [];

    /** 审批条件要用此刻的时间，不认「过去一天里对得上」 */
    private bool $strictTime = false;

    private ?self $old = null;

    private bool $oldLoaded = false;

    /** @var array<string, true> */
    private array $hidden = [];

    /** @param array<int, mixed> $schema */
    public function __construct(private readonly array $schema, private readonly string $zone, private readonly float $nowMs, private readonly float $budget)
    {
        $this->tree = new FieldTree($schema);
        $this->dates = new JsDate($zone);
        $this->deadline = hrtime(true) / 1e9 + $budget;
        foreach ($this->tree->flat as $n) {
            if ($n->isFormula()) {
                $this->rootTargets[] = $n;
                $this->bothKinds = $this->bothKinds || $n->liveFormula !== '';
            }
        }
        foreach ($this->tree->subforms as $sf) {
            foreach ($sf->children as $c) {
                if ($c->mode === 'formula' && $c->defaultFormula !== '') {
                    $this->columnTargets[$sf->id][] = $c;
                }
            }
        }
    }

    public function idle(): bool
    {
        return $this->rootTargets === [] && $this->columnTargets === [];
    }

    private function runtime(float $nowMs): FormulaRuntime
    {
        return new FormulaRuntime($this->tree, $this->dates, $nowMs, $this->deadline);
    }

    /** 把空的字段统一成「填了又清掉」（''）或者「从来没填过」（没有这个键） */
    private function blanks(array $model, bool $touched, array $flip = [], bool $zeroText = true): array
    {
        $fix = static function (array &$values, array $nodes) use ($touched, $flip, $zeroText): void {
            foreach ($nodes as $n) {
                if (self::typedZero($n, $values[$n->id] ?? null)) {
                    $values[$n->id] = $zeroText !== isset($flip[$n->id]) ? '0' : 0.0;

                    continue;
                }
                if (in_array($n->type, ['subform', 'tabs', 'divider', 'query'], true) || ! in_array($values[$n->id] ?? null, [null, '', []], true)) {
                    continue;
                }
                if ($touched !== isset($flip[$n->id])) {
                    $values[$n->id] = in_array($n->type, ['checkbox', 'multi_select'], true) ? [] : '';
                } else {
                    unset($values[$n->id]);
                }
            }
        };
        $fix($model, $this->tree->flat);
        foreach ($this->tree->subforms as $sf) {
            foreach (array_keys($model[$sf->id] ?? []) as $i) {
                $fix($model[$sf->id][$i], $sf->children);
            }
        }

        return $model;
    }

    private static function typedZero(FieldNode $n, mixed $v): bool
    {
        return $n->type === 'number' && ($v === 0.0 || $v === 0) && ! $n->isFormula();
    }

    /** 第 $i 种情形的全部结果；没有这一种返回 null @return array{0: array<string, mixed>, 1: FormulaRuntime, 2: array<string, true>}|null */
    private function variant(array $model, int $i): ?array
    {
        if (! isset($this->combos[$i])) {
            return null;
        }
        if (! isset($this->variants[$i])) {
            $rt = $this->runtime($this->nowMs);
            [$touched, $zeroText, $liveFirst] = $this->combos[$i];
            $settled = $rt->settle($this->blanks($model, $touched, [], $zeroText), $liveFirst);
            $this->variants[$i] = [$settled, $rt, $this->dependents(array_map('strval', array_keys($rt->timed)))];
        }

        return $this->variants[$i];
    }

    private function begin(array $model): void
    {
        $this->variants = $this->extra = [];
        $copy = $model;
        $this->hidden = $this->tree->clearHidden($copy);
        $zeros = $blanks = $both = [];
        $look = static function (array $nodes, array $values) use (&$zeros, &$blanks): void {
            foreach ($nodes as $n) {
                $v = $values[$n->id] ?? null;
                if (self::typedZero($n, $v)) {
                    $zeros[$n->id] = true;
                } elseif (in_array($v, [null, '', []], true)) {
                    $blanks[$n->id] = true;
                }
            }
        };
        $look($this->tree->flat, $model);
        foreach ($this->tree->subforms as $sf) {
            foreach ($model[$sf->id] ?? [] as $row) {
                $look($sf->children, $row);
            }
        }
        foreach ($this->rootTargets as $n) {
            if ($n->liveFormula !== '') {
                $both[$n->id] = true;
            }
        }
        $zero = $zeros !== [];
        $this->swayed = array_map(fn (array $ids): array => $this->dependents(array_map('strval', array_keys($ids))), ['blank' => $blanks, 'zero' => $zeros, 'both' => $both]);
        $this->combos = [];
        foreach ($this->bothKinds ? [true, false] : [true] as $liveFirst) {
            foreach ($zero ? [true, false] : [true] as $zeroText) {
                $this->combos[] = [true, $zeroText, $liveFirst];
                $this->combos[] = [false, $zeroText, $liveFirst];
            }
        }
    }

    /**
     * 新增：以服务端结果为准。
     *
     * @param  bool  $trusted  系统自己生成的单据（docgen）：带来的值不改，只补没带的
     */
    public function create(array $root, array $subforms, bool $trusted = false, ?callable $oldSchema = null): CheckResult
    {
        $r = new CheckResult($root, $subforms);
        $model = $this->tree->model($root, $subforms);
        $this->begin($model);
        foreach ($this->rootTargets as $n) {
            $key = FieldTree::keyIn($n, $root);
            $given = $key === null ? null : $root[$key];
            [$why, $value] = $this->judge($n, null, $given, $key !== null, $model, $r);
            $action = $this->settleCreate($r, $n, null, $why, $key !== null, $trusted, $given, $value, $model, $oldSchema);
            if ($action === 'replace') {
                $r->root = $this->put($r->root, $n, $value);
            } elseif ($action === 'drop') {
                unset($r->root[$key]);
            }
        }
        foreach ($this->columnTargets as $sfId => $columns) {
            $sf = $this->tree->byId[$sfId];
            $sfKey = FieldTree::keyIn($sf, $subforms);
            $at = 0;
            foreach ($sfKey !== null && is_array($subforms[$sfKey]) ? $subforms[$sfKey] : [] as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                foreach ($columns as $c) {
                    $key = FieldTree::keyIn($c, $row);
                    $given = $key === null ? null : $row[$key];
                    [$why, $value] = $this->judge($c, $at, $given, $key !== null, $model, $r);
                    $action = $this->settleCreate($r, $c, $at, $why, $key !== null, $trusted, $given, $value, $model, $oldSchema);
                    if ($action === 'replace') {
                        $r->subforms[$sfKey][$i] = $this->put($r->subforms[$sfKey][$i], $c, $value);
                    } elseif ($action === 'drop') {
                        unset($r->subforms[$sfKey][$i][$key]);
                    }
                }
                $at++;
            }
        }
        $this->spreadUnverified($r);

        return $r;
    }

    /** 新增时对一格怎么办：keep / replace / drop */
    private function settleCreate(CheckResult $r, FieldNode $n, ?int $row, string $why, bool $present, bool $trusted, mixed $given, mixed $value, array $model, ?callable $oldSchema): string
    {
        if ($why === 'ok' || $why === 'unverified' || $why === 'manual') {
            return 'keep';
        }
        if ($why === 'hidden') {
            if (! $present || ValueMatch::stored($n, $given) === null) {
                return 'keep';
            }
            $r->problems[] = $this->problem($n, $row, $trusted ? 'keep' : 'drop', 'hidden', $given, null);

            return $trusted ? 'keep' : 'drop';
        }
        if (! $present) {
            if (ValueMatch::stored($n, $value) === null) {
                return 'keep';
            }
            $r->note('filled');

            return 'replace';
        }
        if ($why === 'time') {
            $r->note('time');

            return $trusted ? 'keep' : 'replace';
        }
        $kind = $this->matchesOldDefinition($n, $row, $given, $model, $oldSchema) ? 'old_definition' : 'mismatch';
        $r->problems[] = $this->problem($n, $row, $trusted ? 'keep' : 'replace', $kind, $given, $value);

        return $trusted ? 'keep' : 'replace';
    }

    /**
     * 编辑：只认库里原值和按当前数据算出的新值。
     *
     * @param  array<string, mixed>|null  $root  本次提交的主表字段（已经按只读、授权裁过）
     * @param  array<string|int, mixed>|null  $subforms  本次提交的子表（整张替换）
     * @param  list<string>  $hiddenIds  对本人隐藏的字段 id（审批人）：他的页面算不准，不能怪他
     */
    public function update(array $storedRoot, array $storedSubforms, ?array $root, ?array $subforms, array $hiddenIds = [], ?callable $oldSchema = null): CheckResult
    {
        $r = new CheckResult($root, $subforms);
        $stored = $this->tree->model($storedRoot, $storedSubforms);
        $model = $this->merge($stored, $root ?? [], $subforms ?? []);
        $this->begin($model);
        $blind = $this->dependents($hiddenIds);

        foreach ($root === null ? [] : $this->rootTargets as $n) {
            $key = FieldTree::keyIn($n, $root);
            if ($key === null) {
                continue;
            }
            $was = $stored[$n->id] ?? null;
            if (ValueMatch::same($n, $root[$key], $was)) {
                $r->checked++;

                continue;
            }
            [$why, $value] = $this->judge($n, null, $root[$key], true, $model, $r);
            if ($why === 'mismatch' && $this->matchesAsIs($n, null, $root[$key], $model)) {
                $why = 'ok';
            }
            $r->root = $this->settleUpdate($r, $n, null, $why, $root[$key], $value, $was, isset($blind[$n->id]), $model, $oldSchema, $r->root, $key);
        }

        foreach ($this->columnTargets as $sfId => $columns) {
            $sf = $this->tree->byId[$sfId];
            $sfKey = $subforms === null ? null : FieldTree::keyIn($sf, $subforms);
            if ($sfKey === null || ! is_array($subforms[$sfKey])) {
                continue;
            }
            $rows = array_filter($subforms[$sfKey], 'is_array');
            $indexes = array_keys($rows);
            foreach ($columns as $c) {
                // 行没有编号：先按行号比，再到剩下的原值里找（插行、删行后行号会错开），每个原值只能用一次
                $pool = array_map(static fn (array $x): mixed => $x[$c->id] ?? null, $stored[$sfId] ?? []);
                $open = [];
                foreach ($indexes as $at => $i) {
                    $key = FieldTree::keyIn($c, $rows[$i]);
                    if ($key !== null && array_key_exists($at, $pool) && ValueMatch::same($c, $rows[$i][$key], $pool[$at])) {
                        unset($pool[$at]);
                        $r->checked++;
                    } else {
                        $open[$at] = [$i, $key];
                    }
                }
                foreach ($open as $at => [$i, $key]) {
                    $given = $key === null ? null : $rows[$i][$key];
                    [$why, $value] = $this->judge($c, $at, $given, $key !== null, $model, $r);
                    if ($why === 'ok' || $why === 'unverified' || $why === 'manual' || $why === 'hidden') {
                        continue;
                    }
                    if ($key === null) {
                        $r->subforms[$sfKey][$i] = $this->put($r->subforms[$sfKey][$i], $c, $value);
                        $r->note('filled');

                        continue;
                    }
                    if ($why === 'mismatch') {
                        foreach ($pool as $p => $old) {
                            if (ValueMatch::same($c, $given, $old)) {
                                unset($pool[$p]);

                                continue 2;
                            }
                        }
                        if ($this->matchesAsIs($c, $at, $given, $model)) {
                            continue;
                        }
                        if ($at >= count($stored[$sfId] ?? [])) {
                            // 编辑时新加的行，等于新增：以服务端结果为准（输完马上点保存时，页面可能还没算完）
                            $r->problems[] = $this->problem($c, $at, 'replace', 'mismatch', $given, $value);
                            $r->subforms[$sfKey][$i][$key] = ValueMatch::stored($c, $value);

                            continue;
                        }
                    }
                    $was = $stored[$sfId][$at][$c->id] ?? null;
                    $r->subforms[$sfKey][$i] = $this->settleUpdate($r, $c, $at, $why, $given, $value, $was, isset($blind[$c->id]), $model, $oldSchema, $r->subforms[$sfKey][$i], $key);
                }
            }
        }
        $this->spreadUnverified($r);

        return $r;
    }

    /** @return array<string, mixed> 处理过的主表或这一行 */
    private function settleUpdate(CheckResult $r, FieldNode $n, ?int $row, string $why, mixed $given, mixed $value, mixed $was, bool $blind,
        array $model, ?callable $oldSchema, array $values, string $key): array
    {
        if ($why === 'ok' || $why === 'unverified' || $why === 'manual') {
            return $values;
        }
        if ($why === 'hidden') {
            if (ValueMatch::stored($n, $given) !== null) {
                $r->problems[] = $this->problem($n, $row, 'reject', 'hidden', $given, null);
            }

            return $values;
        }
        if ($why === 'time') {
            $r->note('time');
            $values[$key] = ValueMatch::stored($n, $value);

            return $values;
        }
        if ($blind) {
            $r->note('hidden_operand');
            $values[$key] = ValueMatch::stored($n, $n->liveFormula !== '' ? $value : $was);

            return $values;
        }
        if ($this->matchesOldDefinition($n, $row, $given, $model, $oldSchema)) {
            $r->problems[] = $this->problem($n, $row, 'replace', 'old_definition', $given, $value);
            $values[$key] = ValueMatch::stored($n, $value);

            return $values;
        }
        $r->problems[] = $this->problem($n, $row, 'reject', 'mismatch', $given, $value);

        return $values;
    }

    /**
     * 给审批条件用的值：只列出和表单里存的不一样的（编辑时没重算的旧值），以及服务端算不准的。
     *
     * @return array{v: int, values: array<string, mixed>, rows: array<string, array<int, array<string, mixed>>>, unverified: list<string>}
     */
    public function approval(array $root, array $subforms): array
    {
        $r = new CheckResult($root, $subforms);
        $model = $this->tree->model($root, $subforms);
        $this->begin($model);
        $this->strictTime = true;
        $out = ['v' => 1, 'values' => [], 'rows' => [], 'unverified' => []];
        foreach ($this->rootTargets as $n) {
            [$why, $value] = $this->judge($n, null, $model[$n->id] ?? null, true, $model, $r);
            if ($why === 'mismatch' || $why === 'time') {
                $out['values'][$n->id] = ValueMatch::stored($n, $value);
            }
        }
        foreach ($this->columnTargets as $sfId => $columns) {
            foreach ($model[$sfId] as $at => $row) {
                foreach ($columns as $c) {
                    [$why, $value] = $this->judge($c, $at, $row[$c->id] ?? null, true, $model, $r);
                    if ($why === 'mismatch' || $why === 'time') {
                        $out['rows'][(string) $sfId][$at][$c->id] = ValueMatch::stored($c, $value);
                    }
                }
            }
        }
        $this->spreadUnverified($r);
        $out['unverified'] = array_map('strval', array_keys($r->unverified));

        return $out;
    }

    /**
     * 校验规则要用、服务端却核对不了的字段。
     *
     * @param  list<string>  $keys  规则用到的字段 code（或 id）
     * @param  bool  $changedOnly  只看这次改了的
     * @return list<FieldNode>
     */
    public function unverifiable(array $storedRoot, array $storedSubforms, ?array $root, ?array $subforms, array $keys, bool $changedOnly): array
    {
        $keys = array_fill_keys($keys, true);
        $targets = array_filter($this->rootTargets, static fn (FieldNode $n): bool => array_intersect_key(array_flip($n->keys), $keys) !== []);
        if ($targets === []) {
            return [];
        }
        $stored = $this->tree->model($storedRoot, $storedSubforms);
        $model = $this->merge($stored, $root ?? [], $subforms ?? []);
        $targets = array_filter($targets, static fn (FieldNode $n): bool => ValueMatch::stored($n, $model[$n->id] ?? null) !== null
            && (! $changedOnly || ! ValueMatch::same($n, $model[$n->id], $stored[$n->id] ?? null)));
        if ($targets === []) {
            return [];
        }
        $this->begin($model);
        $r = new CheckResult(null, null);
        foreach ($this->rootTargets as $n) {
            $this->judge($n, null, $model[$n->id] ?? null, true, $model, $r);
        }
        $this->spreadUnverified($r);

        return array_values(array_filter($targets, static fn (FieldNode $n): bool => isset($r->unverified[$n->id])));
    }

    /** 全部公式字段的 id（核对程序自己出错时，一律当作算不准） @return list<string> */
    public function allTargets(): array
    {
        $out = array_map(static fn (FieldNode $n): string => $n->id, $this->rootTargets);
        foreach ($this->columnTargets as $columns) {
            $out = array_merge($out, array_map(static fn (FieldNode $n): string => $n->id, $columns));
        }

        return $out;
    }

    /**
     * 判断一格。
     *
     * @return array{0: string, 1: mixed}
     *                                    ok 对得上；manual 公式没有结果、允许手填；unverified 算不准；hidden 这个字段现在不显示；
     *                                    time 用到当前时间、对不上；mismatch 对不上。后两种带上服务端的值
     */
    private function judge(FieldNode $n, ?int $row, mixed $given, bool $present, array $model, CheckResult $r): array
    {
        $r->checked++;
        $cell = $row === null ? $n->id : $n->id.'#'.$row;
        $first = $this->variant($model, 0);
        if ($row === null && isset($this->hidden[$n->id])) {
            return ['hidden', null];
        }
        if ($row !== null && ! array_key_exists($n->id, $first[0][$n->subform->id][$row] ?? []) && ! isset($first[1]->unsure[$cell]) && ! isset($first[1]->noResult[$cell])) {
            // 子表里按行隐藏的格：算完被清掉了
            return [$n->visible && $n->relation === null ? 'ok' : 'hidden', null];
        }
        if ($first[1]->stuck($n)) {
            $r->unverified[$n->id] = 'cycle';

            return ['unverified', null];
        }
        $manual = false;
        $unsure = null;
        $timed = false;
        foreach ($this->combos as $i => [$touched, $zeroText, $liveFirst]) {
            if ((! $touched && ! isset($this->swayed['blank'][$n->id])) || (! $zeroText && ! isset($this->swayed['zero'][$n->id])) || (! $liveFirst && ! isset($this->swayed['both'][$n->id]))) {
                continue;
            }
            $v = $this->variant($model, $i);
            $timed = $timed || isset($v[2][$n->id]);
            if (isset($v[1]->unsure[$cell])) {
                $unsure = $v[1]->unsure[$cell];

                continue;
            }
            if (isset($v[1]->noResult[$cell])) {
                $manual = true;

                continue;
            }
            $value = self::at($v[0], $n, $row);
            if ($present && ValueMatch::same($n, $given, $value)) {
                return ['ok', null];
            }
        }
        $fresh = self::at($first[0], $n, $row);
        if ($unsure !== null) {
            $r->unverified[$n->id] = $unsure;

            return ['unverified', null];
        }
        if ($manual) {
            if (ValueMatch::stored($n, $given) === null) {
                return ['ok', null];
            }
            if (! $n->locked() && $n->liveFormula === '') {
                $r->note('manual');
                $r->unverified[$n->id] = 'no_result';

                return ['manual', null];
            }

            return ['mismatch', null]; // 只读字段不可能是手填的
        }
        if ($timed) {
            return [$present && ! $this->strictTime && $this->plausibleTime($n, $row, $given, $model) ? 'ok' : 'time', $fresh];
        }
        if ($present && $this->matchesMixedBlanks($n, $row, $given, $model)) {
            return ['ok', null];
        }

        return ['mismatch', $fresh];
    }

    private static function at(array $model, FieldNode $n, ?int $row): mixed
    {
        return $row === null ? ($model[$n->id] ?? null) : ($model[$n->subform->id][$row][$n->id] ?? null);
    }

    /**
     * 直接或间接用到这些字段的公式（含子表里用到的）。
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    private function dependents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $hit = array_fill_keys($ids, true);
        foreach ($ids as $id) {
            foreach (($this->tree->byId[$id] ?? null)?->children ?? [] as $c) {
                $hit[$c->id] = true;
            }
        }
        $graph = $this->graph ??= $this->runtime($this->nowMs)->dependencies;
        do {
            $more = false;
            foreach ($graph as $id => $deps) {
                if (! isset($hit[$id]) && array_intersect_key(array_flip($deps), $hit) !== []) {
                    $hit[$id] = $more = true;
                }
            }
        } while ($more);

        return $hit;
    }

    /** 用到算不准的字段的公式，一样算不准 */
    private function spreadUnverified(CheckResult $r): void
    {
        if ($r->unverified === []) {
            return;
        }
        $hit = $this->dependents(array_map('strval', array_keys($r->unverified)));
        foreach ($this->allTargets() as $id) {
            if (isset($hit[$id]) && ! isset($r->unverified[$id])) {
                $r->unverified[$id] = 'depends';
            }
        }
    }

    /** 单独按提交来的数据算这一格（别的公式没有跟着重算时，页面上就是这个值） */
    private function matchesAsIs(FieldNode $n, ?int $row, mixed $given, array $model): bool
    {
        foreach ($this->combos as [$touched, $zeroText, $liveFirst]) {
            if (! $liveFirst) {
                break; // 单独算一格时两种公式都会试
            }
            $key = ($touched ? 'a' : 'b').($zeroText ? 'a' : 'b');
            $m = $this->extra['as-is'.$key] ??= (function () use ($model, $touched, $zeroText): array {
                $m = $this->blanks($model, $touched, [], $zeroText);
                $this->tree->clearHidden($m);

                return $m;
            })();
            $rt = $this->variant($model, 0)[1];
            if ($row !== null) {
                $env = $this->extra['env'.$key.$n->subform->id] ??= $rt->rowContext($n->subform, $m);
                $v = [$rt->cellValue($n->subform, $n, $m[$n->subform->id][$row] ?? [], $env, $row)];
            } else {
                $live = $m;
                $done = $rt->live($live);
                $v = [$n->liveFormula !== '' ? $rt->liveValue($n, $m) : null, isset($done[$n->id]) ? $live[$n->id] : null, $rt->rootValue($n, $m)];
            }
            foreach ($v as $x) {
                if ($x !== null && ValueMatch::same($n, $given, $x)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 两种空混着出现：逐个试公式直接用到的空字段和 0，最多 5 个 */
    private function matchesMixedBlanks(FieldNode $n, ?int $row, mixed $given, array $model): bool
    {
        $empty = [];
        foreach ($this->variant($model, 0)[1]->dependencies[$n->id] ?? [] as $id) {
            $d = $this->tree->byId[$id];
            $v = $d->subform === null ? ($model[$id] ?? null) : ($row === null ? 0 : ($model[$d->subform->id][$row][$id] ?? null));
            if (in_array($v, [null, '', []], true) || self::typedZero($d, $v)) {
                $empty[] = $id;
            }
        }
        $k = count($empty);
        if ($k < 2 || $k > 5) {
            return false;
        }
        for ($mask = 1; $mask < (1 << $k) - 1; $mask++) {
            $flip = [];
            foreach ($empty as $b => $id) {
                if (($mask >> $b) & 1) {
                    $flip[$id] = true;
                }
            }
            $m = $this->extra['mix'.implode('|', array_keys($flip))] ??= $this->runtime($this->nowMs)->settle($this->blanks($model, true, $flip));
            if (ValueMatch::same($n, $given, self::at($m, $n, $row))) {
                return true;
            }
        }

        return false;
    }

    /** 用到当前时间的公式：页面上是最后一次改动时算的，提交会晚一些。在过去一天里找一个能对上的时刻 */
    private function plausibleTime(FieldNode $n, ?int $row, mixed $given, array $model): bool
    {
        $tries = [];
        try {
            $at = is_string($given) ? $this->dates->parse($given) : null;
            if ($at !== null) {
                $tries[] = $at;
            }
        } catch (CannotCompute) {
            // 不是时间，按整点试
        }
        for ($h = 0; $h <= 24; $h += $h < 2 ? 1 : 2) {
            $tries[] = $this->nowMs - $h * 3.6e6;
        }
        foreach ($tries as $at) {
            if ($at < $this->nowMs - 8.64e7 || $at > $this->nowMs + 3e5) {
                continue;
            }
            $m = $this->extra['at'.$at] ??= $this->runtime($at)->settle($this->blanks($model, true));
            if (ValueMatch::same($n, $given, self::at($m, $n, $row))) {
                return true;
            }
        }

        return false;
    }

    /** 对不上时再按请求里那一版表单算一次：管理员刚改过公式，开着旧页面的人算出来的就是旧公式的值 */
    private function matchesOldDefinition(FieldNode $n, ?int $row, mixed $given, array $model, ?callable $oldSchema): bool
    {
        if ($oldSchema === null) {
            return false;
        }
        if (! $this->oldLoaded) {
            $this->oldLoaded = true;
            $schema = $oldSchema();
            $this->old = is_array($schema) && $schema !== [] ? new self($schema, $this->zone, $this->nowMs, $this->budget) : null;
            $this->old?->begin($model);
        }
        $old = $this->old;
        $o = $old?->tree->byId[$n->id] ?? null;
        if ($o === null || ($o->defaultFormula === $n->defaultFormula && $o->liveFormula === $n->liveFormula)) {
            return false;
        }
        for ($i = 0; ($v = $old->variant($model, $i)) !== null; $i++) {
            if (ValueMatch::same($n, $given, self::at($v[0], $o, $row))) {
                return true;
            }
        }

        return $old->matchesAsIs($o, $row, $given, $model);
    }

    /** 库里的数据盖上本次提交的 */
    private function merge(array $stored, array $root, array $subforms): array
    {
        $new = $this->tree->model($root, $subforms);
        foreach ($this->tree->subforms as $sf) {
            if (FieldTree::keyIn($sf, $subforms) === null) {
                unset($new[$sf->id]);
            }
        }

        return array_replace($stored, $new);
    }

    private function put(array $values, FieldNode $n, mixed $value): array
    {
        $values[FieldTree::keyIn($n, $values) ?? $n->keys[0]] = ValueMatch::stored($n, $value);

        return $values;
    }

    /** @return array{field: string, row: ?int, title: string, action: string, why: string, gap: string} */
    private function problem(FieldNode $n, ?int $row, string $action, string $why, mixed $given, mixed $value): array
    {
        $title = '「'.$n->title().'」';
        if ($row !== null) {
            $title = '「'.$n->subform->title().'」第 '.($row + 1).' 行的'.$title;
        }

        return ['field' => $n->id, 'row' => $row, 'title' => $title, 'action' => $action, 'why' => $why, 'gap' => self::gap($n, $given, $value)];
    }

    /** 差在哪里，只说大概，不带出字段的值 */
    private static function gap(FieldNode $n, mixed $given, mixed $value): string
    {
        $a = ValueMatch::stored($n, $given);
        $b = ValueMatch::stored($n, $value);
        if ($a === null || $b === null) {
            return $a === null ? 'given_empty' : 'server_empty';
        }
        if (! is_numeric($a) || ! is_numeric($b)) {
            return gettype($a) === gettype($b) ? 'text' : 'type';
        }
        $rel = abs((float) $a - (float) $b) / max(abs((float) $a), abs((float) $b), 1e-12);

        return $rel < 1e-6 ? 'tiny' : ($rel < 0.01 ? 'rounding' : 'large');
    }
}
