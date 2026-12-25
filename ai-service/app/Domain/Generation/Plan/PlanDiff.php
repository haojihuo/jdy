<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 基准蓝图 vs 候选蓝图：按单据、按填写项比出原型要画的东西（契约 43 · 3.5、4.2–4.4）。
 *
 * 自己按栏目 key / 字段 id 比，不用 ChangeDiff（它的 form 存的是单据名、ref 只有删除项带）。
 * 纯函数，不连网、不写库。
 *
 * 产出（PlanPreview 再包上计划信息、会失效项的处理选项、比上一版等）：
 *   forms    单据 key → 原型页（含 fields / flow / prints / state）
 *   cards    总览卡片
 *   links    跨单据连线
 *   invalid  会失效的边（还没配处理选项）
 *   order    页签顺序
 *   folded_related
 */
final class PlanDiff
{
    /** 被删了源头、user 端还在且没动 → 会失效（要客户定）。其余只算「跟着变」 */
    public const INVALID_KINDS = ['carry', 'select_data', 'formula', 'approval_member', 'approval_condition', 'data_flow_source', 'data_flow_field', 'dashboard', 'doc_rule'];

    /** 超过这么多张有改动时，只被引用的灰卡片折叠 */
    public const FOLD_AFTER = 6;

    /** 字段比较时不算「改了」的键（排版、顺序） */
    private const IGNORED_FIELD_KEYS = ['order', 'layoutSpan', 'effectiveSpan', 'layoutSpanCustomized', 'typeLabel', 'tabId', 'subformWidth'];

    private Blueprint $base;

    private Blueprint $cand;

    /** @var array<string, string> 栏目 key → 名字（改前改后合起来，改后优先） */
    private array $names = [];

    /** @var array<string, array<string, string>> form => fid => status（add/change/delete/same） */
    private array $status = [];

    /** @var array<string, array<string, array>> form => fid => entry */
    private array $entries = [];

    private bool $published;

    /** @var list<string> 只因源头被删、在原型里先清掉的带值规则（边 id）：不算模型自己改掉了引用 */
    private array $deadCarries = [];

    /** @var array<string, string> 会失效项 id → 已选的处理办法 */
    private array $resolved = [];

    /**
     * @param  array  $refsBefore  ReferenceIndex(base)，可已并入平台读回的边
     * @param  array  $refsAfter  ReferenceIndex(candidate)
     * @param  array<string, string>  $resolved  会失效项 id → 已选的处理办法（上一版选过的）
     * @param  list<string>  $deadCarries  PlannedFields::withoutDeadCarries 清掉的带值规则（边 id）
     * @return array<string, mixed>
     */
    public static function compute(Blueprint $base, Blueprint $cand, array $refsBefore, array $refsAfter, bool $published, array $resolved = [], array $deadCarries = []): array
    {
        $self = new self;
        $self->base = $base;
        $self->cand = $cand;
        $self->published = $published;
        $self->deadCarries = $deadCarries;
        $self->resolved = $resolved;

        return $self->run($refsBefore, $refsAfter, $resolved);
    }

    private function run(array $before, array $after, array $resolved): array
    {
        foreach ([$this->base, $this->cand] as $bp) {
            foreach ($bp->columns() as $c) {
                $this->names[(string) ($c['key'] ?? '')] = (string) ($c['name'] ?? '');
            }
            foreach ($bp->dataFlows() as $f) {
                $this->names[ReferenceIndex::DF_PREFIX.(string) ($f['pattern_code'] ?? '')] = (string) ($f['name'] ?? '');
            }
        }

        $baseForms = $this->formKeys($this->base);
        $candForms = $this->formKeys($this->cand);
        $allForms = array_values(array_unique([...array_keys($baseForms), ...array_keys($candForms)]));

        $forms = [];
        $formLines = [];

        // 1. 逐张单据比填写项
        foreach ($allForms as $key) {
            $presence = isset($baseForms[$key], $candForms[$key]) ? 'both' : (isset($candForms[$key]) ? 'new' : 'removed');
            [$entries, $lines] = $this->diffForm($key, $presence, $after, $before);
            $this->entries[$key] = $entries;
            $formLines[$key] = $lines;
            $forms[$key] = ['presence' => $presence];
        }

        // 2. 挪（第一期启发式）
        $moves = $this->detectMoves($before, $after);

        // 3. 跟着变 / 会失效
        $invalid = [];
        $touchedReports = [];
        $printCauses = [];
        $nodeCauses = [];
        foreach ($before['edges'] ?? [] as $edge) {
            $tForm = (string) ($edge['target']['form'] ?? '');
            $tField = $edge['target']['field'] ?? null;
            $tStatus = $this->touch($tForm, $tField);
            if ($tStatus === null) {
                continue;
            }
            $cause = $this->cause($tForm, $tField, $tStatus);
            $kind = (string) $edge['kind'];
            $uForm = (string) ($edge['user']['form'] ?? '');
            $uField = $edge['user']['field'] ?? null;
            $deleted = $tStatus === 'delete' || $tStatus === 'removed' || $tStatus === 'moved_out';

            if ($kind === 'subform') {
                continue; // 删子表连带删列：列自己会出现在删除里
            }
            if ($kind === 'print_field') {
                // 一张打印样式有多处受影响时，先说「删了」（会空一格）那一处
                $pk = (string) ($edge['user']['print'] ?? '');
                if (! isset($printCauses[$uForm][$pk]) || ($deleted && ! $printCauses[$uForm][$pk]['deleted'])) {
                    $printCauses[$uForm][$pk] = $cause + ['deleted' => $deleted];
                }

                continue;
            }
            if ($kind === 'approval_field_perm' && ! $deleted) {
                continue;
            }

            $userAlive = $this->userAlive($edge);
            $userUntouched = $userAlive && $this->userUntouched($edge);
            $edgeGone = ! $this->hasEdge($after, (string) $edge['id']);
            // 引用的目标删了、用的一方还在：要客户定。用的一方被顺手改了（比如改成必填）也一样，
            // 判的是这条引用还指不指着删掉的东西（计划模式真实试用 S2）。只有模型自己把这条引用改掉了
            // （不是因为源头删了才被清掉的）才不再问
            $rewired = $edgeGone && ! in_array((string) $edge['id'], $this->deadCarries, true);
            $mustDecide = $userAlive && $deleted && in_array($kind, self::INVALID_KINDS, true) && ($userUntouched || ! $rewired);
            if (! $userUntouched && ! $mustDecide) {
                continue;
            }

            $itemId = 'inv_'.$edge['id'];
            $choice = $resolved[$itemId] ?? null;

            if ($deleted && in_array($kind, self::INVALID_KINDS, true)) {
                // 上一版选过处理办法，这一版这条关系确实断了且 user 端还在：算处理了。
                // 「改成手填」：源头删了的带值规则落地后会被清掉，断了就算；其余（一起删 / 换一项）要模型自己改掉这条引用
                $done = match ($choice) {
                    null, 'keep_source' => false,
                    'manual' => $edgeGone,
                    default => $rewired,
                };
                if ($done) {
                    continue;
                }
                $invalid[] = ['edge' => $edge, 'cause' => $cause, 'previous_choice' => $choice];
                if ($uField !== null && isset($this->entries[$uForm][$uField])) {
                    $this->mark($uForm, (string) $uField, 'invalid', $cause, $itemId);
                } elseif (str_starts_with($uForm, ReferenceIndex::DF_PREFIX) || $kind === 'dashboard') {
                    $touchedReports[$uForm] ??= ['cause' => $cause, 'invalid' => $itemId, 'field' => $tField, 'form' => $tForm];
                } elseif (($edge['user']['node'] ?? null) !== null) {
                    $nodeCauses[$uForm][(string) $edge['user']['node']] ??= $cause + ['invalid' => $itemId];
                }

                continue;
            }

            if ($uField !== null && isset($this->entries[$uForm][$uField])) {
                $this->mark($uForm, (string) $uField, 'affected', $cause, null);
            } elseif (str_starts_with($uForm, ReferenceIndex::DF_PREFIX) || $kind === 'dashboard') {
                $touchedReports[$uForm] ??= ['cause' => $cause, 'invalid' => null, 'field' => $tField, 'form' => $tForm];
            } elseif (($edge['user']['node'] ?? null) !== null) {
                $nodeCauses[$uForm][(string) $edge['user']['node']] ??= $cause + ['invalid' => null];
            }
        }

        // 4. 报表 / 看板
        $reports = $this->diffReports($touchedReports);

        // 5. 组装单据页
        $pages = [];
        foreach ($allForms as $key) {
            $presence = $forms[$key]['presence'];
            $flow = $this->diffFlow($key, $nodeCauses[$key] ?? []);
            $prints = $this->diffPrints($key, $printCauses[$key] ?? []);
            $fields = $this->nest(array_values($this->entries[$key]));
            $changedField = array_filter($this->entries[$key], static fn (array $e): bool => $e['status'] !== 'same');
            $flowChanged = $flow !== null && $flow['state'] !== 'same';
            $printChanged = array_filter($prints, static fn (array $p): bool => $p['status'] !== 'same') !== [];
            $state = match (true) {
                $presence === 'new' => 'new',
                $presence === 'removed' => 'removed',
                $changedField !== [] || $formLines[$key] !== [] || $flowChanged || $printChanged => 'changed',
                default => 'same',
            };
            $pages[$key] = [
                'name' => $this->names[$key] ?? $key,
                'kind' => $this->nodeType($key),
                'group' => $this->groupName($key),
                'state' => $state,
                'header_note' => match ($state) {
                    'new' => '新的单据。下面的填写项是预计的，搭好后可能多几项或少几项。',
                    'removed' => '这张单据整张删掉，已有的数据不再显示。',
                    default => null,
                },
                'estimated' => $state === 'new',
                'records' => $this->records($state),
                'fields' => $fields,
                'flow' => $flow,
                'prints' => $prints,
                '_lines' => [...$formLines[$key], ...$this->flowLines($flow), ...$this->printLines($prints)],
            ];
        }
        foreach ($reports as $key => $page) {
            $pages[$key] = $page;
        }
        // W1：看板（对话里能改了），改到的看板一页，组件当条目列出；没改的看板不进原型（也不当「关联」灰卡）
        foreach (DashboardPlanDiff::pages($this->base, $this->cand, $this->published) as $key => $page) {
            if ($page['state'] !== 'same') {
                $pages[$key] = $page;
            }
        }

        // 6. 只被引用的单据（直接相连一层）
        $active = array_keys(array_filter($pages, static fn (array $p): bool => $p['state'] !== 'same'));
        $related = [];
        foreach ([$before, $after] as $idx) {
            foreach ($idx['edges'] ?? [] as $e) {
                if (! ($e['cross_form'] ?? false)) {
                    continue;
                }
                $u = (string) $e['user']['form'];
                $t = (string) $e['target']['form'];
                if (in_array($u, $active, true) && ! in_array($t, $active, true)) {
                    $related[$t] = true;
                }
                if (in_array($t, $active, true) && ! in_array($u, $active, true)) {
                    $related[$u] = true;
                }
            }
        }
        $foldRelated = count($active) > self::FOLD_AFTER;
        foreach (array_keys($related) as $key) {
            if (! isset($pages[$key])) {
                continue;
            }
            $pages[$key]['state'] = 'related';
            $pages[$key]['header_note'] = '这张不改，只是和这次改的单据有关联。';
            $pages[$key]['records'] = $this->records('related');
        }

        // 7. 卡片、顺序
        $cards = [];
        $order = [];
        $rank = ['changed' => 0, 'new' => 1, 'removed' => 2, 'follows' => 3, 'related' => 4];
        $keys = array_keys(array_filter($pages, static fn (array $p): bool => $p['state'] !== 'same'));
        usort($keys, fn (string $a, string $b): int => [$rank[$pages[$a]['state']] ?? 9, $this->position($a)] <=> [$rank[$pages[$b]['state']] ?? 9, $this->position($b)]);
        $folded = 0;
        $out = [];
        foreach ($keys as $key) {
            $page = $pages[$key];
            // 折叠的灰卡片仍放在 cards[] 里，folded_related 只告诉前端有几张（前端先收起、点开再画；plan-handoff/B.md 第 5 节）
            if ($page['state'] === 'related' && $foldRelated) {
                $folded++;
            }
            $cards[] = $this->card($key, $page);
            $order[] = $key;
            unset($page['_lines']);
            $out[$key] = $page;
        }

        return [
            'cards' => $cards,
            'forms' => $out,
            'order' => $order,
            'folded_related' => $folded,
            'links' => $this->links($before, $after, $moves, $order),
            'invalid' => $invalid,
            'moves' => $moves,
            'deleted' => $this->deletedList(),
        ];
    }

    // ---------- 单据 ----------

    /** @return array<string, true> */
    private function formKeys(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->formColumns() as $c) {
            $out[(string) $c['key']] = true;
        }

        return $out;
    }

    /** @return array{0: array<string, array>, 1: list<string>} */
    private function diffForm(string $key, string $presence, array $after, array $before): array
    {
        $bFields = $presence === 'new' ? [] : $this->base->fields($key);
        $aFields = $presence === 'removed' ? [] : $this->cand->fields($key);
        $bById = [];
        foreach ($bFields as $f) {
            $bById[(string) ($f['id'] ?? '')] = $f;
        }
        $aById = [];
        foreach ($aFields as $f) {
            $aById[(string) ($f['id'] ?? '')] = $f;
        }
        $carriedAfter = $this->carriedMap($after, $key);
        $carriedBefore = $this->carriedMap($before, $key);
        $entries = [];
        $lines = [];

        // 改后的顺序为主，删掉的插在原来的位置附近（末尾）
        foreach ($aFields as $f) {
            $id = (string) ($f['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $type = PlainFieldType::describe($f, $this->nameOf(...), isset($carriedAfter[$id]), $carriedAfter[$id] ?? null);
            if (! isset($bById[$id])) {
                $entries[$id] = $this->entry($key, $f, 'add', $type) + ['text' => '加「'.$this->label($f).'」'];
                if ($presence === 'new') {
                    $entries[$id]['estimated'] = true;
                }
                $this->status[$key][$id] = 'add';

                continue;
            }
            $changes = $this->fieldChanges($bById[$id], $f, isset($carriedBefore[$id]), isset($carriedAfter[$id]), $carriedBefore[$id] ?? null, $carriedAfter[$id] ?? null);
            if ($changes === []) {
                $entries[$id] = $this->entry($key, $f, 'same', $type);
                $this->status[$key][$id] = 'same';

                continue;
            }
            $beforeType = PlainFieldType::describe($bById[$id], $this->nameOf(...), isset($carriedBefore[$id]), $carriedBefore[$id] ?? null);
            $entry = $this->entry($key, $f, 'change', $type) + [
                'changes' => $changes,
                'text' => implode('；', array_column($changes, 'text')),
            ];
            if ($beforeType !== $type) {
                $entry['before'] = $beforeType;
            }
            if (in_array('type', array_column($changes, 'what'), true) && $this->published) {
                $entry['warn'] = '老单子上已经填的内容改完后怎么显示，以实际试过为准';
            }
            $entries[$id] = $entry;
            $this->status[$key][$id] = 'change';
        }
        foreach ($bFields as $f) {
            $id = (string) ($f['id'] ?? '');
            if ($id === '' || isset($aById[$id])) {
                continue;
            }
            $type = PlainFieldType::describe($f, $this->nameOf(...), isset($carriedBefore[$id]), $carriedBefore[$id] ?? null);
            $entries[$id] = $this->entry($key, $f, 'delete', $type) + ['text' => '删掉「'.$this->label($f).'」'];
            $this->status[$key][$id] = 'delete';
        }

        if ($presence === 'both') {
            $bc = $this->base->findColumn($key) ?? [];
            $ac = $this->cand->findColumn($key) ?? [];
            if (($bc['name'] ?? '') !== ($ac['name'] ?? '')) {
                $lines[] = '改名：「'.($bc['name'] ?? '').'」→「'.($ac['name'] ?? '').'」';
            }
            if (($bc['parent_key'] ?? null) !== ($ac['parent_key'] ?? null)) {
                $lines[] = '挪到「'.$this->nameOf((string) ($ac['parent_key'] ?? '')).'」下面';
            }
            if (($bc['node_type'] ?? '') !== ($ac['node_type'] ?? '')) {
                $lines[] = ($ac['node_type'] ?? '') === 'flow_form' ? '改成要走审批的单据' : '改成不走审批的单据';
            }
            $bOrder = array_values(array_filter(array_map(static fn (array $f): string => (string) ($f['id'] ?? ''), $bFields), static fn (string $id): bool => isset($aById[$id])));
            $aOrder = array_values(array_filter(array_map(static fn (array $f): string => (string) ($f['id'] ?? ''), $aFields), static fn (string $id): bool => isset($bById[$id])));
            if ($bOrder !== $aOrder) {
                $lines[] = '调整了填写项的先后顺序';
            }
        }

        return [$entries, $lines];
    }

    /** @return list<array{what: string, before: string, after: string, text: string}> */
    private function fieldChanges(array $b, array $a, bool $carriedB, bool $carriedA, ?string $fromB, ?string $fromA): array
    {
        $label = $this->label($a);
        $out = [];
        if ($this->label($b) !== $label) {
            $out[] = ['what' => 'label', 'before' => $this->label($b), 'after' => $label, 'text' => '「'.$this->label($b).'」改名为「'.$label.'」'];
        }
        $tb = PlainFieldType::describe($b, $this->nameOf(...), $carriedB, $fromB);
        $ta = PlainFieldType::describe($a, $this->nameOf(...), $carriedA, $fromA);
        $typeChanged = ($b['type'] ?? '') !== ($a['type'] ?? '')
            || ($b['specialSettings']['__targetFormKey'] ?? null) !== ($a['specialSettings']['__targetFormKey'] ?? null);
        if ($typeChanged) {
            $out[] = ['what' => 'type', 'before' => $tb['plain'], 'after' => $ta['plain'], 'text' => '「'.$label.'」：'.$tb['plain'].' → '.$ta['plain']];
        }
        if ((bool) ($b['required'] ?? false) !== (bool) ($a['required'] ?? false)) {
            $req = (bool) ($a['required'] ?? false);
            $out[] = ['what' => 'required', 'before' => $req ? '可以不填' : '必填', 'after' => $req ? '必填' : '可以不填', 'text' => '「'.$label.'」改成'.($req ? '必填' : '可以不填')];
        }
        if (($b['parentId'] ?? null) !== ($a['parentId'] ?? null)) {
            $out[] = ['what' => 'parent', 'before' => '', 'after' => '', 'text' => '「'.$label.'」换了所在的位置'];
        }
        $sb = is_array($b['specialSettings'] ?? null) ? $b['specialSettings'] : [];
        $sa = is_array($a['specialSettings'] ?? null) ? $a['specialSettings'] : [];
        foreach ([
            'options' => '的选项改了',
            'mappingRules' => '自动带出的内容改了',
            'selectedDisplayFields' => '选的时候显示的内容改了',
            'defaultFormulaText' => '的计算方式改了',
        ] as $k => $text) {
            if (! $typeChanged && self::canon($sb[$k] ?? null) !== self::canon($sa[$k] ?? null)) {
                $out[] = ['what' => $k === 'defaultFormulaText' ? 'formula' : ($k === 'options' ? 'options' : 'relation'), 'before' => '', 'after' => '', 'text' => '「'.$label.'」'.$text];
            }
        }
        if ($out === []) {
            $strip = function (array $f): array {
                $f = array_diff_key($f, array_flip(self::IGNORED_FIELD_KEYS));

                return $f;
            };
            if (self::canon($strip($b)) !== self::canon($strip($a))) {
                $out[] = ['what' => 'settings', 'before' => '', 'after' => '', 'text' => '「'.$label.'」的设置改了'];
            }
        }

        return $out;
    }

    private function entry(string $form, array $f, string $status, array $type): array
    {
        $id = (string) ($f['id'] ?? '');
        $parent = $f['parentId'] ?? null;

        return [
            'id' => $form.':'.$id,
            'ref' => $id,
            'label' => $this->label($f),
            'status' => $status,
            'type' => $type,
            'required' => (bool) ($f['required'] ?? false),
            'full_row' => ($f['layoutSpan'] ?? '') === 'full' || in_array((string) ($f['type'] ?? ''), ['subform', 'textarea', 'rich_text'], true),
            'parent' => is_string($parent) && $parent !== '' ? $parent : null,
        ] + ($this->impactFor($status) ?? []);
    }

    private function impactFor(string $status): ?array
    {
        if (! in_array($status, ['delete', 'moved_out', 'change', 'invalid', 'affected'], true)) {
            return null;
        }

        return ['impact' => $this->published
            ? ['status' => 'pending']
            : ['status' => 'none', 'text' => '还没发布，没有真实数据（演示数据会一起清掉）']];
    }

    private function mark(string $form, string $fid, string $status, array $cause, ?string $invalidId): void
    {
        $e = $this->entries[$form][$fid];
        $e['status'] = $status;
        $e['cause'] = ['form' => $cause['form'], 'item' => $cause['item'], 'text' => $cause['text']];
        if ($status === 'invalid') {
            $e['invalid_id'] = $invalidId;
            $e['text'] = '「'.$e['label'].'」会失效，要你定';
        } else {
            $e['text'] = '「'.$e['label'].'」跟着'.$this->nameOf($cause['form']).'变';
        }
        $e += $this->impactFor($status) ?? [];
        $this->entries[$form][$fid] = $e;
    }

    /** 子表的列收进子表下面 @param list<array> $flat @return list<array> */
    private function nest(array $flat): array
    {
        $byRef = [];
        foreach ($flat as $i => $e) {
            $byRef[$e['ref']] = $i;
        }
        $children = [];
        $top = [];
        foreach ($flat as $i => $e) {
            if ($e['parent'] !== null && isset($byRef[$e['parent']])) {
                $children[$e['parent']][] = $e;

                continue;
            }
            $top[] = $i;
        }
        $out = [];
        foreach ($top as $i) {
            $e = $flat[$i];
            if (isset($children[$e['ref']])) {
                $e['children'] = $children[$e['ref']];
            }
            $out[] = $e;
        }

        return $out;
    }

    /** 这次被改到的东西：返回状态（change/delete/removed/moved_out），没改返回 null */
    private function touch(string $form, ?string $field): ?string
    {
        if (! isset($this->entries[$form]) && ! str_starts_with($form, ReferenceIndex::DF_PREFIX)) {
            return null;
        }
        if (str_starts_with($form, ReferenceIndex::DF_PREFIX)) {
            $code = substr($form, strlen(ReferenceIndex::DF_PREFIX));
            $b = $this->flowByCode($this->base, $code);
            $a = $this->flowByCode($this->cand, $code);

            return $b !== null && $a === null ? 'removed' : null;
        }
        $presence = $this->formKeys($this->cand)[$form] ?? null;
        if ($presence === null) {
            return 'removed';
        }
        if ($field === null) {
            $bc = $this->base->findColumn($form) ?? [];
            $ac = $this->cand->findColumn($form) ?? [];

            return ($bc['name'] ?? '') !== ($ac['name'] ?? '') ? 'change' : null;
        }
        $s = $this->status[$form][$field] ?? null;

        return in_array($s, ['change', 'delete', 'moved_out'], true) ? $s : null;
    }

    /** @return array{form: string, item: ?string, text: string} */
    private function cause(string $form, ?string $field, string $status): array
    {
        $name = $this->nameOf($form);
        if ($field === null || $status === 'removed') {
            return ['form' => $form, 'item' => null, 'text' => $status === 'removed' ? '因为'.$name.'整张删了' : '因为'.$name.'改了'];
        }
        $label = $this->fieldLabel($form, $field);
        $verb = match ($status) {
            'delete' => '删了',
            'moved_out' => '挪走了',
            default => '改了',
        };

        return ['form' => $form, 'item' => $form.':'.$field, 'text' => '因为'.$name.'的「'.$label.'」'.$verb];
    }

    private function userAlive(array $edge): bool
    {
        $u = $edge['user'];
        $form = (string) $u['form'];
        if (str_starts_with($form, ReferenceIndex::DF_PREFIX)) {
            return $this->flowByCode($this->cand, substr($form, strlen(ReferenceIndex::DF_PREFIX))) !== null;
        }
        if ($edge['kind'] === 'dashboard') {
            return $this->cand->findColumn($form) !== null;
        }
        if (! isset($this->formKeys($this->cand)[$form])) {
            return false;
        }
        if (($u['field'] ?? null) !== null) {
            return in_array($this->status[$form][(string) $u['field']] ?? null, ['same', 'change'], true);
        }
        if (($u['node'] ?? null) !== null) {
            return $this->nodeById($this->cand, $form, (string) $u['node']) !== null;
        }

        return true;
    }

    private function userUntouched(array $edge): bool
    {
        $u = $edge['user'];
        $form = (string) $u['form'];
        if (str_starts_with($form, ReferenceIndex::DF_PREFIX)) {
            $code = substr($form, strlen(ReferenceIndex::DF_PREFIX));

            return self::canon($this->flowByCode($this->base, $code)['data'] ?? null) === self::canon($this->flowByCode($this->cand, $code)['data'] ?? null);
        }
        if (($u['field'] ?? null) !== null) {
            return ($this->status[$form][(string) $u['field']] ?? null) === 'same';
        }
        if (($u['node'] ?? null) !== null) {
            $node = (string) $u['node'];

            return self::canon($this->nodeById($this->base, $form, $node)) === self::canon($this->nodeById($this->cand, $form, $node));
        }

        return true;
    }

    private function hasEdge(array $index, string $id): bool
    {
        foreach ($index['edges'] ?? [] as $e) {
            if (($e['id'] ?? null) === $id) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> 本单被「带入」的字段 id → 来源单 key */
    private function carriedMap(array $index, string $form): array
    {
        $out = [];
        foreach ($index['edges'] ?? [] as $e) {
            if ($e['kind'] === 'carry' && $e['user']['form'] === $form && $e['user']['field'] !== null) {
                $out[(string) $e['user']['field']] = (string) $e['target']['form'];
            }
        }

        return $out;
    }

    // ---------- 挪 ----------

    /**
     * 第一期「挪」（契约 43 · 4.4，试用后放宽）：
     *  ① B 单新加一项、A 单删了同名（或常见同义叫法）的一项，两张单之间有关联（谁选谁都算）；
     *  ② B 单本来就有一项是从 A 单那一项带过来的，A 单删了它，方案把 B 单这一项改了、也不再从 A 单带（改成在 B 单自己填）。
     * 都不搬老数据。
     *
     * @return list<array{from_form: string, from: string, to_form: string, to: string, label: string}>
     */
    private function detectMoves(array $before, array $after): array
    {
        $moves = [];
        foreach ($this->status as $toForm => $fields) {
            foreach ($fields as $toId => $s) {
                if ($s !== 'add') {
                    continue;
                }
                $label = (string) $this->entries[$toForm][$toId]['label'];
                foreach ($this->status as $fromForm => $fromFields) {
                    if ($fromForm === $toForm || ! $this->related($toForm, $fromForm, $before, $after)) {
                        continue;
                    }
                    foreach ($fromFields as $fromId => $fs) {
                        if (($this->status[$fromForm][$fromId] ?? null) !== 'delete' || ! self::sameMeaning((string) $this->entries[$fromForm][$fromId]['label'], $label)) {
                            continue;
                        }
                        $moves[] = $this->markMove((string) $fromForm, (string) $fromId, (string) $toForm, (string) $toId, false);

                        continue 3;
                    }
                }
            }
        }

        foreach ($before['edges'] ?? [] as $edge) {
            $id = (string) ($edge['id'] ?? '');
            if (($edge['kind'] ?? '') !== 'carry' || ! ($edge['cross_form'] ?? false) || $this->hasEdge($after, $id)) {
                continue;
            }
            $fromForm = (string) $edge['target']['form'];
            $fromId = (string) ($edge['target']['field'] ?? '');
            $toForm = (string) $edge['user']['form'];
            $toId = (string) ($edge['user']['field'] ?? '');
            if ($fromId === '' || $toId === '' || ($this->status[$fromForm][$fromId] ?? null) !== 'delete'
                || ! in_array($this->status[$toForm][$toId] ?? null, ['same', 'change'], true)) {
                continue;
            }
            // 改成在 B 单自己填：客户选了「留着，改成手填」，或模型自己去掉了这条带值规则并改了这一项
            $manual = ($this->resolved['inv_'.$id] ?? null) === 'manual';
            $byModel = ! in_array($id, $this->deadCarries, true) && $this->status[$toForm][$toId] === 'change';
            if (! $manual && ! $byModel) {
                continue;
            }
            if (! self::sameMeaning((string) $this->entries[$fromForm][$fromId]['label'], (string) $this->entries[$toForm][$toId]['label'])) {
                continue;
            }
            $moves[] = $this->markMove($fromForm, $fromId, $toForm, $toId, true);
        }

        return $moves;
    }

    /** @return array{from_form: string, from: string, to_form: string, to: string, label: string} */
    private function markMove(string $fromForm, string $fromId, string $toForm, string $toId, bool $existing): array
    {
        $fromName = $this->nameOf($fromForm);
        $toName = $this->nameOf($toForm);
        $this->status[$fromForm][$fromId] = 'moved_out';
        $this->status[$toForm][$toId] = 'moved_in';
        $out = $this->entries[$fromForm][$fromId];
        $out['status'] = 'moved_out';
        $out['text'] = '「'.$out['label'].'」挪到'.$toName;
        $out['move'] = ['to_form' => $toForm, 'to_item' => $toForm.':'.$toId, 'text' => '挪到'.$toName.' →',
            'data' => ['auto' => false, 'text' => '老数据不会自动搬过去，留在'.$fromName.'的老记录里只能查看']];
        $this->entries[$fromForm][$fromId] = $out;
        $in = $this->entries[$toForm][$toId];
        $in['status'] = 'moved_in';
        $in['text'] = $existing
            ? '「'.$in['label'].'」从'.$fromName.'挪来，改成在'.$toName.'填'
            : '加「'.$in['label'].'」（从'.$fromName.'挪来）';
        $in['move'] = ['from_form' => $fromForm, 'from_item' => $fromForm.':'.$fromId, 'text' => '← 从'.$fromName.'挪来', 'existing' => $existing,
            'data' => ['auto' => false, 'text' => $existing
                ? '老单子上已经带过来的内容还在，新单子从现在起在'.$toName.'填'
                : '老数据不会自动搬过来，新'.$toName.'从现在起填']];
        unset($in['impact']);
        $in += $this->impactFor('moved_in') ?? [];
        $this->entries[$toForm][$toId] = $in;

        return ['from_form' => $fromForm, 'from' => $fromId, 'to_form' => $toForm, 'to' => $toId, 'label' => (string) $in['label']];
    }

    /** 两张单之间有关联：改前或改后有一条跨单的引用（谁选谁、谁带谁都算） */
    private function related(string $a, string $b, array $before, array $after): bool
    {
        if ($this->selectsFrom($a, $b) || $this->selectsFrom($b, $a)) {
            return true;
        }
        foreach ([$before, $after] as $index) {
            foreach ($index['edges'] ?? [] as $e) {
                $pair = [(string) ($e['user']['form'] ?? ''), (string) ($e['target']['form'] ?? '')];
                if ($pair === [$a, $b] || $pair === [$b, $a]) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 同一个意思的两个名字：折叠后一样，或换成常见叫法后一样（「整改截止日期」＝「整改期限」） */
    public static function sameMeaning(string $a, string $b): bool
    {
        $norm = static function (string $s): string {
            $s = ReferenceIndex::fold($s);

            return (string) preg_replace(
                ['/(截止日期|截止时间|截止日|到期日期|到期日|到期时间|完成期限|期限日期)/u', '/(说明|附注)$/u', '/(门店名称|门店名|店名)/u', '/责任人/u', '/图片/u'],
                ['期限', '备注', '门店', '负责人', '照片'],
                $s,
            );
        };
        $x = $norm($a);

        return $x !== '' && $x === $norm($b);
    }

    private function selectsFrom(string $form, string $target): bool
    {
        foreach ($this->cand->fields($form) as $f) {
            if (($f['type'] ?? '') === 'select_data' && ($f['specialSettings']['__targetFormKey'] ?? null) === $target) {
                return true;
            }
        }

        return false;
    }

    // ---------- 审批流 ----------

    private function diffFlow(string $form, array $nodeCauses): ?array
    {
        $b = $this->flowFor($this->base, $form);
        $a = $this->flowFor($this->cand, $form);
        if ($b === null && $a === null) {
            return null;
        }
        $bn = $this->flatNodes($b['flow']['nodes'] ?? []);
        $an = $this->flatNodes($a['flow']['nodes'] ?? []);
        $nodes = [];
        foreach ($an as $id => $node) {
            $old = $bn[$id] ?? null;
            $status = $old === null ? 'add' : (self::canon($old) === self::canon($node) ? 'same' : 'change');
            $entry = ['id' => $id, 'name' => (string) ($node['name'] ?? ''), 'who' => $this->who($node, $form), 'status' => $status,
                'field_perms' => $this->permDiff($form, $old['fields'] ?? [], $node['fields'] ?? [])];
            if ($status === 'same' && isset($nodeCauses[$id])) {
                $entry['status'] = $nodeCauses[$id]['invalid'] !== null ? 'invalid' : 'affected';
                $entry['cause'] = ['form' => $nodeCauses[$id]['form'], 'item' => $nodeCauses[$id]['item'], 'text' => $nodeCauses[$id]['text']];
                if ($nodeCauses[$id]['invalid'] !== null) {
                    $entry['invalid_id'] = $nodeCauses[$id]['invalid'];
                }
            }
            $nodes[] = $entry;
        }
        foreach ($bn as $id => $node) {
            if (! isset($an[$id])) {
                $nodes[] = ['id' => $id, 'name' => (string) ($node['name'] ?? ''), 'who' => $this->who($node, $form), 'status' => 'delete', 'field_perms' => []];
            }
        }
        $state = match (true) {
            $b === null => 'new',
            $a === null => 'removed',
            self::canon($b['flow'] ?? null) !== self::canon($a['flow'] ?? null) => 'changed',
            default => 'same',
        };

        return [
            'state' => $state,
            'nodes' => $nodes,
            'running' => $this->published
                ? ['status' => 'unknown', 'text' => '在流程里的单子有多少张没查到']
                : ['status' => 'none', 'text' => '还没发布，没有在流程里的单子'],
            'after' => [],
        ];
    }

    private function permDiff(string $form, array $before, array $after): array
    {
        $map = static function (array $perms): array {
            $o = [];
            foreach ($perms as $p) {
                if (is_array($p) && ($p['fieldId'] ?? '') !== '') {
                    $o[(string) $p['fieldId']] = (string) ($p['visibility'] ?? '');
                }
            }

            return $o;
        };
        $b = $map($before);
        $a = $map($after);
        $out = [];
        foreach ($a as $fid => $vis) {
            if (! array_key_exists($fid, $b) || $b[$fid] !== $vis) {
                $out[] = ['item' => $form.':'.$fid, 'label' => $this->fieldLabel($form, $fid), 'visibility' => $vis, 'status' => array_key_exists($fid, $b) ? 'change' : 'add'];
            }
        }
        foreach ($b as $fid => $vis) {
            if (! array_key_exists($fid, $a)) {
                $out[] = ['item' => $form.':'.$fid, 'label' => $this->fieldLabel($form, $fid), 'visibility' => $vis, 'status' => 'delete'];
            }
        }

        return $out;
    }

    private function who(array $node, string $form): string
    {
        $ap = is_array($node['approver'] ?? null) ? $node['approver'] : [];

        return match ((string) ($ap['mode'] ?? '')) {
            'initiator' => '发起人',
            'deptLeader' => (int) ($ap['deptLeaderLevel'] ?? 1) <= 1 ? '直属上级' : '第'.(int) $ap['deptLeaderLevel'].'级主管',
            'memberField' => '「'.((string) ($ap['memberFieldLabel'] ?? '') ?: $this->fieldLabel($form, (string) ($ap['memberFieldId'] ?? ''))).'」里的人',
            'member' => \App\Domain\Composer\MentionApprover::describe($ap),
            'members' => '指定的人',
            'roles' => '指定的角色',
            default => (string) ($node['type'] ?? '') === 'condition' ? '按条件分支' : '',
        };
    }

    /** @return array<string, array> */
    private function flatNodes(array $nodes): array
    {
        $out = [];
        $walk = function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $n) {
                if (! is_array($n)) {
                    continue;
                }
                $id = (string) ($n['id'] ?? '');
                if ($id !== '') {
                    $out[$id] = array_diff_key($n, ['branches' => 1, 'children' => 1]);
                }
                foreach (is_array($n['branches'] ?? null) ? $n['branches'] : [] as $br) {
                    $walk(is_array($br['children'] ?? null) ? $br['children'] : []);
                }
                if (is_array($n['children'] ?? null)) {
                    $walk($n['children']);
                }
            }
        };
        $walk($nodes);

        return $out;
    }

    private function nodeById(Blueprint $bp, string $form, string $id): ?array
    {
        $flow = $this->flowFor($bp, $form);
        if ($flow === null) {
            return null;
        }
        $found = null;
        $walk = function (array $nodes) use (&$walk, &$found, $id): void {
            foreach ($nodes as $n) {
                if (! is_array($n) || $found !== null) {
                    continue;
                }
                if ((string) ($n['id'] ?? '') === $id) {
                    $found = $n;

                    return;
                }
                foreach (is_array($n['branches'] ?? null) ? $n['branches'] : [] as $br) {
                    if ((string) ($br['id'] ?? '') === $id) {
                        $found = $br;

                        return;
                    }
                    $walk(is_array($br['children'] ?? null) ? $br['children'] : []);
                }
                if (is_array($n['children'] ?? null)) {
                    $walk($n['children']);
                }
            }
        };
        $walk(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []);

        return $found;
    }

    private function flowFor(Blueprint $bp, string $form): ?array
    {
        foreach ($bp->approvalFlows() as $f) {
            if (($f['__columnKey'] ?? null) === $form) {
                return $f;
            }
        }

        return null;
    }

    private function flowLines(?array $flow): array
    {
        if ($flow === null) {
            return [];
        }

        return match ($flow['state']) {
            'new' => ['加审批流程'],
            'removed' => ['去掉审批流程'],
            'changed' => ['审批流程改了：'.implode('、', array_map(
                static fn (array $n): string => match ($n['status']) {
                    'add' => '加「'.$n['name'].'」',
                    'delete' => '去掉「'.$n['name'].'」',
                    default => '「'.$n['name'].'」改了',
                },
                array_slice(array_values(array_filter($flow['nodes'], static fn (array $n): bool => in_array($n['status'], ['add', 'delete', 'change'], true))), 0, 3),
            )) ?: '审批流程改了'],
            default => [],
        };
    }

    // ---------- 打印 ----------

    private function diffPrints(string $form, array $causes): array
    {
        $by = static function (Blueprint $bp) use ($form): array {
            $o = [];
            foreach ($bp->printTemplates() as $t) {
                if (($t['__columnKey'] ?? null) === $form) {
                    $o[(string) ($t['name'] ?? '')] = $t;
                }
            }

            return $o;
        };
        $b = $by($this->base);
        $a = $by($this->cand);
        $out = [];
        foreach ($a as $name => $t) {
            if (! isset($b[$name])) {
                $out[] = ['name' => $name, 'status' => 'add'];
            } elseif (self::canon($b[$name]['data'] ?? null) !== self::canon($t['data'] ?? null)) {
                $out[] = ['name' => $name, 'status' => 'change'];
            } elseif (isset($causes[$name])) {
                $c = $causes[$name];
                $out[] = ['name' => $name, 'status' => 'affected', 'cause' => $c['text'].($c['deleted'] ? '，打印样式里这一格会空着' : '，打印样式跟着变')];
            } else {
                $out[] = ['name' => $name, 'status' => 'same'];
            }
        }
        foreach ($b as $name => $t) {
            if (! isset($a[$name])) {
                $out[] = ['name' => $name, 'status' => 'delete'];
            }
        }

        return $out;
    }

    private function printLines(array $prints): array
    {
        $lines = [];
        foreach ($prints as $p) {
            $line = match ($p['status']) {
                'add' => '加打印样式「'.$p['name'].'」',
                'delete' => '删掉打印样式「'.$p['name'].'」',
                'change' => '打印样式「'.$p['name'].'」重新生成',
                'affected' => '打印样式「'.$p['name'].'」跟着变',
                default => null,
            };
            if ($line !== null) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    // ---------- 报表 ----------

    private function flowByCode(Blueprint $bp, string $code): ?array
    {
        foreach ($bp->dataFlows() as $f) {
            if (($f['pattern_code'] ?? null) === $code) {
                return $f;
            }
        }

        return null;
    }

    /** @return array<string, array> */
    private function diffReports(array $touched): array
    {
        $codes = [];
        foreach ([$this->base, $this->cand] as $bp) {
            foreach ($bp->dataFlows() as $f) {
                $codes[(string) ($f['pattern_code'] ?? '')] = true;
            }
        }
        $pages = [];
        foreach (array_keys($codes) as $code) {
            if ($code === '') {
                continue;
            }
            $key = ReferenceIndex::DF_PREFIX.$code;
            $b = $this->flowByCode($this->base, $code);
            $a = $this->flowByCode($this->cand, $code);
            $name = (string) (($a ?? $b)['name'] ?? $code);
            $state = match (true) {
                $b === null => 'new',
                $a === null => 'removed',
                self::canon($b['data'] ?? null) !== self::canon($a['data'] ?? null) || ($b['__columnKey'] ?? null) !== ($a['__columnKey'] ?? null) => 'changed',
                isset($touched[$key]) => 'follows',
                default => 'same',
            };
            $fields = [];
            $lines = [];
            if ($state === 'follows') {
                $t = $touched[$key];
                $item = [
                    'id' => $key.':'.($t['field'] ?? 'source'),
                    'ref' => (string) ($t['field'] ?? 'source'),
                    'label' => $t['field'] !== null ? $this->fieldLabel($t['form'], (string) $t['field']) : $name,
                    'status' => $t['invalid'] !== null ? 'invalid' : 'affected',
                    'type' => PlainFieldType::report(),
                    'cause' => ['form' => $t['cause']['form'], 'item' => $t['cause']['item'], 'text' => $t['cause']['text']],
                    'text' => $t['invalid'] !== null ? '「'.$name.'」会失效，要你定' : '「'.$name.'」跟着变',
                    'required' => false, 'full_row' => false, 'parent' => null,
                ];
                if ($t['invalid'] !== null) {
                    $item['invalid_id'] = $t['invalid'];
                }
                $fields[] = $item;
                $lines[] = $item['text'];
            } elseif ($state !== 'same') {
                $status = ['new' => 'add', 'removed' => 'delete', 'changed' => 'change'][$state];
                $text = ['new' => '加报表「'.$name.'」', 'removed' => '删掉报表「'.$name.'」', 'changed' => '报表「'.$name.'」重新生成'][$state];
                $fields[] = ['id' => $key.':report', 'ref' => 'report', 'label' => $name, 'status' => $status, 'type' => PlainFieldType::report(),
                    'text' => $text, 'required' => false, 'full_row' => false, 'parent' => null];
                $lines[] = $text;
            }
            $source = (string) (($a ?? $b)['__columnKey'] ?? '');
            $pages[$key] = [
                'name' => $name,
                'kind' => 'report',
                'group' => '报表',
                'state' => $state,
                'header_note' => $source !== '' ? '按'.$this->nameOf($source).'统计' : null,
                'estimated' => false,
                'records' => ['status' => 'not_applicable'],
                'fields' => $fields,
                'flow' => null,
                'prints' => [],
                '_lines' => $lines,
            ];
        }

        return $pages;
    }

    // ---------- 卡片、连线 ----------

    private function card(string $key, array $page): array
    {
        $counts = ['add' => 0, 'change' => 0, 'delete' => 0, 'invalid' => 0];
        $lines = [];
        $walk = function (array $fields) use (&$walk, &$counts, &$lines): void {
            foreach ($fields as $f) {
                switch ($f['status']) {
                    case 'add': case 'moved_in': $counts['add']++;
                        break;
                    case 'change': case 'affected': $counts['change']++;
                        break;
                    case 'delete': case 'moved_out': $counts['delete']++;
                        break;
                    case 'invalid': $counts['invalid']++;
                        break;
                }
                if ($f['status'] !== 'same' && isset($f['text'])) {
                    $lines[] = $f['text'];
                }
                $walk($f['children'] ?? []);
            }
        };
        $walk($page['fields']);
        if ($page['state'] === 'new') {
            $lines = ['整张新单据：'.implode('、', array_slice(array_map(static fn (array $f): string => $f['label'], $page['fields']), 0, 3)).(count($page['fields']) > 3 ? '……' : '').'（预计）'];
        }
        if ($page['state'] === 'removed') {
            $lines = ['整张删掉'];
        }
        foreach ($page['_lines'] as $l) {
            $lines[] = $l;
        }
        // 「N 处」按填写项算；只改了名字、审批、打印的单据按那几行算
        $n = array_sum($counts) ?: ($page['kind'] === 'report' ? 0 : count($page['_lines']));
        $badges = match ($page['state']) {
            'new' => ['新的'],
            'removed' => ['整张删除'],
            'related' => ['关联 · 不改'],
            'follows' => ['报表 · 跟着变'],
            default => $n > 0 ? [$n.' 处'] : [],
        };
        if ($counts['invalid'] > 0) {
            $badges[] = '要你定';
        }

        return [
            'form' => $key,
            'name' => $page['name'],
            'group' => $page['group'],
            'kind' => $page['kind'],
            'state' => $page['state'],
            'is_new' => $page['state'] === 'new',
            'is_removed' => $page['state'] === 'removed',
            'related_only' => $page['state'] === 'related',
            'counts' => $counts,
            'lines' => $page['state'] === 'related' ? [] : array_slice(array_values(array_unique($lines)), 0, 6),
            'badges' => $badges,
            'changed_since_previous' => false,
            'changed_since_view' => false,
        ];
    }

    /** @param list<string> $visible */
    private function links(array $before, array $after, array $moves, array $visible): array
    {
        $group = static fn (string $kind): string => $kind === 'data_flow_field' ? 'data_flow_source' : $kind;
        $lines = [];
        $collect = function (array $index, string $side) use (&$lines, $group): void {
            foreach ($index['edges'] ?? [] as $e) {
                if (! ($e['cross_form'] ?? false) || ! in_array($e['kind'], ReferenceIndex::CROSS_KINDS, true)) {
                    continue;
                }
                $from = (string) $e['target']['form'];
                $to = (string) $e['user']['form'];
                $k = $group((string) $e['kind']);
                $lk = $from.'|'.$to.'|'.$k;
                $lines[$lk]['edges'][$e['id']][$side] = $e;
                $lines[$lk] += ['from' => $from, 'to' => $to, 'kind' => $k];
            }
        };
        $collect($before, 'before');
        $collect($after, 'after');

        $out = [];
        foreach ($lines as $lk => $line) {
            if (! in_array($line['from'], $visible, true) && ! in_array($line['to'], $visible, true)) {
                continue;
            }
            $fields = [];
            $states = [];
            foreach ($line['edges'] as $pair) {
                $e = $pair['after'] ?? $pair['before'];
                $tField = $e['target']['field'] ?? null;
                $uField = $e['user']['field'] ?? null;
                $s = match (true) {
                    ! isset($pair['before']) => 'added',
                    ! isset($pair['after']) => 'removed',
                    $this->touch((string) $e['target']['form'], $tField) !== null
                        || ($uField !== null && ! in_array($this->status[(string) $e['user']['form']][(string) $uField] ?? 'same', ['same'], true)) => 'changed',
                    default => 'unchanged',
                };
                $states[] = $s;
                if ($line['kind'] === 'select_data') {
                    $fields[] = ['from' => null, 'to' => $uField, 'status' => $s];
                } elseif ($line['kind'] === 'data_flow_source') {
                    if ($tField !== null) {
                        $fields[] = ['from' => $tField, 'to' => null, 'status' => $s];
                    }
                } elseif ($line['kind'] === 'doc_rule' && $tField === null && $uField === null) {
                    // R2：整条规则那一条边只管线的状态，不是哪一项对哪一项
                } else {
                    $fields[] = ['from' => $tField, 'to' => $uField, 'status' => $s];
                }
            }
            $uniq = array_values(array_unique($states));
            $status = count($uniq) === 1 ? $uniq[0] : 'changed';
            $out[] = [
                'id' => 'l_'.substr(sha1($lk), 0, 8),
                'from' => $line['from'],
                'to' => $line['to'],
                'kind' => $line['kind'],
                'label' => $this->linkLabel($line['kind'], $line['from'], $line['to'], $status),
                'status' => $status,
                'fields' => $fields,
            ];
        }
        foreach ($moves as $m) {
            $out[] = [
                'id' => 'l_'.substr(sha1($m['from_form'].'|'.$m['to_form'].'|move|'.$m['from']), 0, 8),
                'from' => $m['from_form'],
                'to' => $m['to_form'],
                'kind' => 'move',
                'label' => '「'.$m['label'].'」挪过去',
                'status' => 'moved',
                'fields' => [['from' => $m['from'], 'to' => $m['to']]],
            ];
        }

        return $out;
    }

    private function linkLabel(string $kind, string $from, string $to, string $status): string
    {
        $f = $this->nameOf($from);
        $t = $this->nameOf($to);
        $base = match ($kind) {
            'select_data' => $t.'从'.$f.'里选',
            'carry' => $t.'从'.$f.'自动带出',
            'display' => '选'.$f.'时显示几项',
            'data_flow_source' => '按'.$f.'统计',
            'dashboard' => '看板用'.$f.'的数据',
            'doc_rule' => $f.'自动生成'.$t,
            default => '有关联',
        };

        return match ($status) {
            'added' => $base.'（新加）',
            'removed' => $base.'（断开）',
            'changed' => $base.'（有变化）',
            default => $base,
        };
    }

    // ---------- 小工具 ----------

    /** @return list<array{form: string, field: ?string, label: string, moved: bool}> */
    private function deletedList(): array
    {
        $out = [];
        foreach ($this->entries as $form => $fields) {
            foreach ($fields as $fid => $e) {
                if (in_array($e['status'], ['delete', 'moved_out'], true)) {
                    $out[] = ['form' => $form, 'field' => (string) $fid, 'label' => $e['label'], 'moved' => $e['status'] === 'moved_out'];
                }
            }
        }

        return $out;
    }

    private function records(string $state): array
    {
        if ($state === 'new') {
            return ['status' => 'none', 'text' => '新单据，还没有数据'];
        }

        return $this->published ? ['status' => 'pending'] : ['status' => 'none', 'text' => '还没发布，没有真实数据（演示数据会一起清掉）'];
    }

    public function nameOf(string $key): string
    {
        return $this->names[$key] ?? '';
    }

    private function label(array $f): string
    {
        return (string) ($f['label'] ?? '');
    }

    private function fieldLabel(string $form, string $fid): string
    {
        if (isset($this->entries[$form][$fid])) {
            return $this->entries[$form][$fid]['label'];
        }
        foreach ([$this->cand, $this->base] as $bp) {
            foreach ($bp->fields($form) as $f) {
                if ((string) ($f['id'] ?? '') === $fid) {
                    return $this->label($f);
                }
            }
        }

        return '';
    }

    private function nodeType(string $key): string
    {
        $c = $this->cand->findColumn($key) ?? $this->base->findColumn($key) ?? [];

        return (string) ($c['node_type'] ?? 'form');
    }

    private function groupName(string $key): ?string
    {
        $c = $this->cand->findColumn($key) ?? $this->base->findColumn($key) ?? [];
        $parent = (string) ($c['parent_key'] ?? '');

        return $parent !== '' ? ($this->names[$parent] ?? null) : null;
    }

    private function position(string $key): int
    {
        foreach ([$this->cand, $this->base] as $bp) {
            foreach ($bp->columns() as $i => $c) {
                if (($c['key'] ?? null) === $key) {
                    return $i;
                }
            }
        }

        return 10000;
    }

    /** 规范化 JSON：键排序，用来比「一样不一样」 */
    public static function canon(mixed $value): string
    {
        return json_encode(self::sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }

    private static function sortKeys(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v);
        }

        return array_map(self::sortKeys(...), $v);
    }
}
