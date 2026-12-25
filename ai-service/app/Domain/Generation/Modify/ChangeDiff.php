<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Artifacts\ApprovalFlowBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use Throwable;

/**
 * 改之前和改之后的蓝图到底差了什么，用业务话说出来。
 *
 * 这是「说改好了」的唯一依据：回复、自检、需求锁、破坏性确认都从这里取，不再念方案的文字说明。
 * 实测里「已按方案执行：自动提醒…」而系统里只多了一个手填单选，就是因为回复取自方案摘要。
 *
 * 每一项带：
 *  - text：给用户看的一句话；
 *  - loss：这一项会丢掉什么（不为 null 就是破坏性改动，要先确认）；
 *  - names：这一项涉及的业务名字（表单、字段、步骤），用来和方案、用户原话对账；
 *  - lock：这一项定下来的东西，记进需求锁，后面的改动不能悄悄推翻。
 */
final class ChangeDiff
{
    /** @var list<array{kind: string, text: string, loss: string|null, form: string, names: list<string>, lock: array|null, ref: string}> */
    public array $items = [];

    /** @var array<string, string> formKey => 改完后的审批顺序（只记动过的） */
    public array $chains = [];

    public static function between(Blueprint $before, Blueprint $after, ?PatternCatalog $patterns = null): self
    {
        $diff = new self;
        $diff->columns($before, $after);
        $diff->fields($before, $after);
        $diff->flows($before, $after, $patterns);
        $diff->dataFlows($before, $after);
        $diff->cascades($before, $after);
        $diff->prints($before, $after);
        // W1：看板（加图、换图、换主题、调布局、新建 / 删除看板）
        $diff->dashboards($before, $after);
        // R2：单据生成规则（一张单做完自动生成另一张）
        $diff->docRules($before, $after);

        return $diff;
    }

    /** 单据生成规则的变化（R2，明细见 Ops\DocRuleDiff）。kind：doc_rule_added / doc_rule_changed / doc_rule_removed / doc_rule_unready（还没配上） */
    private function docRules(Blueprint $before, Blueprint $after): void
    {
        foreach (Ops\DocRuleDiff::items($before, $after) as $item) {
            // 因为单据被删而跟着去掉的规则不单独说（连带一段已经说过单据删了）
            if ($item['kind'] === 'removed' && (! $after->isFormColumn($item['source']) || ! $after->isFormColumn($item['target']))) {
                continue;
            }
            // 狠测 M2：不是这次说的 —— 推断出来的规则不算「这次实际改了」；字段变了以后自动重新对的项（mappings 等）也不算改了规则
            if (in_array($item['kind'], ['added', 'unready'], true) && Ops\DocRuleDiff::inferred($after, $item['ref'])) {
                continue;
            }
            if ($item['kind'] === 'changed' && ! Ops\DocRuleDiff::meaningChanged($before, $after, $item['ref'])) {
                continue;
            }
            $this->add('doc_rule_'.$item['kind'], $item['text'], null, (string) $item['names'][0], $item['names'], null, $item['ref']);
        }
    }

    /**
     * 看板的变化（W1，明细见 Ops\DashboardDiff）。kind 统一以 dashboard_ 开头；只有整块看板删掉算要确认的丢失。
     */
    private function dashboards(Blueprint $before, Blueprint $after): void
    {
        foreach (Ops\DashboardDiff::items($before, $after) as $item) {
            $loss = $item['kind'] === 'board_removed' ? $item['text'].'（上面的图表一起删掉）' : null;
            $this->add('dashboard_'.$item['kind'], $item['text'], $loss, (string) ($item['names'][0] ?? ''), $item['names'], null, $item['ref']);
        }
    }

    /**
     * 补丁器说改了、差异里却一条都没认出来（比如以后新加的操作还没教给这里）：用补丁器自己的记录兜底，
     * 绝不能因为认不出就说「系统没有任何改动」。
     *
     * @param  array<int, array{level?: string, code?: string, message?: string}>  $notes
     */
    public function fallbackTo(array $notes, int $applied): self
    {
        if ($this->items !== [] || $applied === 0) {
            return $this;
        }

        foreach ($notes as $note) {
            $message = trim((string) ($note['message'] ?? ''));

            if ($message !== '' && ($note['level'] ?? 'info') !== 'error') {
                $this->add('note', \App\Support\Text::rtrim($message, '。'), null, '', []);
            }
        }

        if ($this->items === []) {
            $this->add('note', '改了 '.$applied.' 处设置（右边能看到）', null, '', []);
        }

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /** @return list<string> */
    public function lines(): array
    {
        return array_values(array_map(static fn (array $i): string => $i['text'], $this->items));
    }

    /** @return list<array> 会丢东西的那几项 */
    public function losses(): array
    {
        return array_values(array_filter($this->items, static fn (array $i): bool => $i['loss'] !== null));
    }

    /** 拿来和方案、原话对账的整段文字：改动描述 + 涉及的名字 + 改完后的审批顺序 */
    public function haystack(): string
    {
        $parts = [];

        foreach ($this->items as $item) {
            $parts[] = $item['text'];
            $parts[] = implode(' ', $item['names']);
        }

        return implode("\n", [...$parts, ...array_values($this->chains)]);
    }

    /** @return list<array> */
    public function locks(): array
    {
        return array_values(array_filter(array_map(static fn (array $i): ?array => $i['lock'], $this->items)));
    }

    /** @return list<string> 改完后的审批顺序，按表单 */
    public function chainLines(Blueprint $after): array
    {
        $lines = [];

        foreach ($this->chains as $formKey => $chain) {
            $lines[] = '「'.self::formName($after, $formKey).'」现在的审批顺序：'.$chain;
        }

        return $lines;
    }

    // ---------- 栏目 ----------

    private function columns(Blueprint $before, Blueprint $after): void
    {
        $old = $before->columnsByKey();
        $new = $after->columnsByKey();

        foreach ($new as $key => $column) {
            $name = (string) ($column['name'] ?? $key);
            $type = (string) ($column['node_type'] ?? '');

            if (! isset($old[$key])) {
                if (in_array($type, ['dashboard', 'aggregate'], true)) {
                    continue;
                }

                $what = match ($type) {
                    'group' => '分组',
                    'flow_form' => '要审批的单据',
                    default => '单据',
                };
                $pending = in_array($type, ['form', 'flow_form'], true) && $after->fields($key) === [];
                $this->add('form_added', '新建了'.$what.'「'.$name.'」'.($pending ? '（里面的填写项接着生成）' : ''), null, $name, [$name],
                    in_array($type, ['form', 'flow_form'], true) ? ['scope' => 'form', 'formKey' => $key, 'ref' => $key, 'attr' => 'present', 'value' => true, 'label' => $name] : null);

                continue;
            }

            $oldName = (string) ($old[$key]['name'] ?? $key);

            if ($oldName !== $name) {
                $this->add('form_renamed', '「'.$oldName.'」改名为「'.$name.'」', null, $name, [$oldName, $name]);
            }

            if (($old[$key]['node_type'] ?? '') === 'form' && $type === 'flow_form') {
                $this->add('form_converted', '「'.$name.'」改成了要审批的单据', null, $name, [$name],
                    ['scope' => 'form', 'formKey' => $key, 'ref' => $key, 'attr' => 'flow', 'value' => true, 'label' => $name]);
            }

            if (($old[$key]['parent_key'] ?? null) !== ($column['parent_key'] ?? null)) {
                $parent = (string) (($new[(string) ($column['parent_key'] ?? '')]['name'] ?? null) ?? '最上层');
                $this->add('form_moved', '「'.$name.'」挪到了「'.$parent.'」下面', null, $name, [$name, $parent]);
            }
        }

        foreach ($old as $key => $column) {
            if (isset($new[$key]) || in_array((string) ($column['node_type'] ?? ''), ['dashboard', 'aggregate'], true)) {
                continue;
            }

            $name = (string) ($column['name'] ?? $key);
            $isForm = in_array((string) ($column['node_type'] ?? ''), ['form', 'flow_form'], true);
            $count = count($before->fields($key));
            // 分组本身不装数据：里面的单据删了各有各的丢失项，挪走了就什么都没丢
            $this->add('form_removed', '删除了「'.$name.'」', $isForm
                ? '「'.$name.'」整张单据'.($count > 0 ? '（'.$count.' 个填写项' : '（').($before->get('forms.'.$key) !== null && self::flowOf($before, $key) !== null ? '、审批流程' : '').'）会一起没有'
                : null, $name, [$name], null, (string) $key);
        }
    }

    // ---------- 字段 ----------

    private function fields(Blueprint $before, Blueprint $after): void
    {
        foreach ($after->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $formName = (string) ($column['name'] ?? $key);

            if ($before->findColumn($key) === null || $before->fields($key) === []) {
                // 新表单、或者这一轮才生成字段的表单：整体算「新建」，不逐项列
                continue;
            }

            $old = array_column($before->fields($key), null, 'id');
            $new = array_column($after->fields($key), null, 'id');

            foreach ($new as $id => $field) {
                $label = (string) ($field['label'] ?? $id);
                $parent = self::parentLabel($new, $field);
                $where = $parent !== '' ? '「'.$parent.'」里' : '';

                if (! isset($old[$id])) {
                    if ($parent !== '' && ! isset($old[(string) $field['parentId']])) {
                        continue;   // 新子表的列，随子表一起说
                    }

                    $type = (string) ($field['type'] ?? '');
                    $extra = $type === 'subform'
                        ? '（每行填：'.implode('、', self::childLabels($new, (string) $id)).'）'
                        : self::optionsText($field);
                    // W3：新加的计算项把算法说出来
                    if (($field['specialSettings']['defaultMode'] ?? '') === 'formula') {
                        $extra .= '（自动算：'.(string) ($field['specialSettings']['defaultFormulaText'] ?? '').'）';
                    }
                    $this->add('field_added', '「'.$formName.'」'.$where.'加了「'.$label.'」'.(($field['required'] ?? false) ? '（必填）' : '').$extra, null, $formName, [$formName, $label],
                        ['scope' => 'field', 'formKey' => $key, 'ref' => (string) $id, 'attr' => 'present', 'value' => true, 'label' => $label]);

                    continue;
                }

                $this->fieldChanges($key, $formName, $where, $old[$id], $field);
            }

            $oldOrder = array_values(array_intersect(array_keys(array_filter($old, static fn (array $f): bool => ($f['parentId'] ?? null) === null)), array_keys($new)));
            $newOrder = array_values(array_intersect(array_keys(array_filter($new, static fn (array $f): bool => ($f['parentId'] ?? null) === null)), array_keys($old)));

            if ($oldOrder !== $newOrder) {
                $labels = array_map(static fn (string $id): string => (string) ($new[$id]['label'] ?? $id), array_slice($newOrder, 0, 6));
                $this->add('field_order', '「'.$formName.'」的填写顺序调整为：'.implode('、', $labels).(count($newOrder) > 6 ? '…' : ''), null, $formName, [$formName, ...$labels]);
            }

            foreach ($old as $id => $field) {
                if (isset($new[$id])) {
                    continue;
                }

                $parent = self::parentLabel($old, $field);

                if ($parent !== '' && ! isset($new[(string) $field['parentId']])) {
                    continue;   // 整张子表删了，随子表一起说
                }

                $label = (string) ($field['label'] ?? $id);
                $isSub = ($field['type'] ?? '') === 'subform';
                $this->add('field_removed', '「'.$formName.'」'.($parent !== '' ? '「'.$parent.'」里' : '').'去掉了「'.$label.'」',
                    '「'.$formName.'」的「'.$label.'」'.($isSub ? '整张明细（'.implode('、', self::childLabels($old, (string) $id)).'）' : '这一项').'，已经填过的内容不再显示',
                    $formName, [$formName, $label], null, (string) $id);
            }
        }
    }

    private function fieldChanges(string $formKey, string $formName, string $where, array $old, array $new): void
    {
        $id = (string) ($new['id'] ?? '');
        $label = (string) ($new['label'] ?? $id);
        $oldLabel = (string) ($old['label'] ?? $id);
        $at = '「'.$formName.'」'.($where !== '' ? $where : '的').'「'.$label.'」';
        $names = array_values(array_unique([$formName, $label, $oldLabel]));

        if ($oldLabel !== $label) {
            $this->add('field_renamed', '「'.$formName.'」'.$where.'「'.$oldLabel.'」改名为「'.$label.'」', null, $formName, $names);
        }

        $oldReq = (bool) ($old['required'] ?? false);
        $newReq = (bool) ($new['required'] ?? false);

        if ($oldReq !== $newReq) {
            $this->add('field_required', $at.($newReq ? '改为必填' : '改为选填'), null, $formName, $names,
                ['scope' => 'field', 'formKey' => $formKey, 'ref' => $id, 'attr' => 'required', 'value' => $newReq, 'label' => $label]);
        }

        if ((bool) ($old['readonly'] ?? false) !== (bool) ($new['readonly'] ?? false)) {
            $this->add('field_readonly', $at.(($new['readonly'] ?? false) ? '改为只读（谁都不能填）' : '改为可以填写'), null, $formName, $names,
                ['scope' => 'field', 'formKey' => $formKey, 'ref' => $id, 'attr' => 'readonly', 'value' => (bool) ($new['readonly'] ?? false), 'label' => $label]);
        }

        if (($old['visible'] ?? true) !== ($new['visible'] ?? true)) {
            $this->add('field_visible', $at.(($new['visible'] ?? true) ? '重新显示' : '隐藏了'), null, $formName, $names);
        }

        $oldType = (string) ($old['type'] ?? '');
        $newType = (string) ($new['type'] ?? '');

        if ($oldType !== $newType) {
            $this->add('field_type', $at.'从「'.FieldTypeVocabulary::label($oldType).'」改成「'.FieldTypeVocabulary::label($newType).'」'.self::optionsText($new), null, $formName, $names,
                ['scope' => 'field', 'formKey' => $formKey, 'ref' => $id, 'attr' => 'type', 'value' => $newType, 'label' => $label]);
        } elseif (self::optionList($old) !== self::optionList($new) && FieldTypeVocabulary::supportsOptions($newType)) {
            $this->add('field_options', $at.self::optionsText($new, '的选项改为：'), null, $formName, $names);
        }

        if (($old['layoutSpan'] ?? null) !== ($new['layoutSpan'] ?? null)) {
            $this->add('field_span', $at.'调整了宽度', null, $formName, $names);
        }

        if (trim((string) ($old['description'] ?? '')) !== trim((string) ($new['description'] ?? ''))) {
            $this->add('field_description', $at.'补了填写说明', null, $formName, $names);
        }

        // 复测 D4 · N7：下拉改成选人时 defaultValue 从 "" 变成没有这个键，以前就说「设了默认值」，其实什么都没设
        $oldDefault = self::defaultOf($old);
        $newDefault = self::defaultOf($new);

        if ($oldDefault !== $newDefault) {
            $this->add('field_default', $at.($newDefault === null ? '去掉了默认值' : '设了默认值：'.$newDefault), null, $formName, $names);
        }

        $oldSelf = (bool) ($old['specialSettings']['defaultCurrentAccount'] ?? false) && self::isMemberType($oldType);
        $newSelf = (bool) ($new['specialSettings']['defaultCurrentAccount'] ?? false) && self::isMemberType((string) ($new['type'] ?? ''));

        if ($oldSelf !== $newSelf) {
            $this->add('field_default', $at.($newSelf ? '默认先填成当前登录的人（谁建单就先填谁，可以再改）' : '不再默认填当前登录的人'), null, $formName, $names);
        }

        if (($old['specialSettings']['__targetFormKey'] ?? null) !== ($new['specialSettings']['__targetFormKey'] ?? null)
            && ($new['specialSettings']['__targetFormKey'] ?? null) !== null) {
            $this->add('field_relation', $at.'改为从另一张单据里选', null, $formName, $names);
        }

        // ---- W3：公式、自动编号、选了带出 ----
        $oldFormula = ($old['specialSettings']['defaultMode'] ?? '') === 'formula' ? (string) ($old['specialSettings']['defaultFormulaText'] ?? '') : '';
        $newFormula = ($new['specialSettings']['defaultMode'] ?? '') === 'formula' ? (string) ($new['specialSettings']['defaultFormulaText'] ?? '') : '';

        if ($oldFormula !== $newFormula) {
            $this->add('field_formula', $at.($newFormula === '' ? '不再自动算，改回由人填' : '改为自动算：'.$newFormula), null, $formName, $names);
        }

        if ($newType === 'serial_number' && ($old['specialSettings']['rules'] ?? null) !== ($new['specialSettings']['rules'] ?? null)) {
            $this->add('field_serial', $at.'的自动编号规则改了', null, $formName, $names);
        }

        $oldMap = array_column(is_array($old['specialSettings']['mappingRules'] ?? null) ? $old['specialSettings']['mappingRules'] : [], 'targetFieldLabel');
        $newMap = array_column(is_array($new['specialSettings']['mappingRules'] ?? null) ? $new['specialSettings']['mappingRules'] : [], 'targetFieldLabel');

        if ($oldMap !== $newMap && $newMap !== []) {
            $this->add('field_fill', $at.'选了以后自动带出：'.implode('、', $newMap), null, $formName, [...$names, ...$newMap]);
        }

        $oldAi = $old['specialSettings']['aiBindings'] ?? null;
        $newAi = $new['specialSettings']['aiBindings'] ?? null;

        if ($oldAi !== $newAi) {
            $this->add('field_ai', $at.(\App\Domain\Generation\ExtWords::of($newAi ? '挂上了 AI 小工具' : '取下了 AI 小工具')), null, $formName, $names);
        }
    }

    // ---------- 审批流 ----------

    private function flows(Blueprint $before, Blueprint $after, ?PatternCatalog $patterns): void
    {
        $keys = array_unique(array_merge(
            array_map(static fn (array $f): string => (string) ($f['__columnKey'] ?? ''), $before->approvalFlows()),
            array_map(static fn (array $f): string => (string) ($f['__columnKey'] ?? ''), $after->approvalFlows()),
        ));

        foreach ($keys as $key) {
            if ($key === '' || $after->findColumn($key) === null) {
                continue;   // 表单都删了，栏目那里已经说过
            }

            $formName = self::formName($after, $key);
            $old = self::flowOf($before, $key);
            $new = self::flowOf($after, $key);
            $oldNodes = self::nodesOf($old, $before, $key, $patterns);
            $newNodes = self::nodesOf($new, $after, $key, $patterns);

            if ($oldNodes === $newNodes && ($old['pattern_code'] ?? null) === ($new['pattern_code'] ?? null)) {
                continue;
            }

            $oldChain = self::chain($oldNodes);
            $newChain = self::chain($newNodes);

            if ($oldNodes === []) {
                if ($newNodes !== []) {
                    $this->add('flow_added', '「'.$formName.'」配上了审批：'.$newChain, null, $formName, [$formName, ...self::nodeNames($newNodes)]);
                    $this->chains[$key] = $newChain;
                }

                continue;
            }

            $replaced = ($old['pattern_code'] ?? null) !== ($new['pattern_code'] ?? null)
                || (($new['flow']['nodes'] ?? []) === [] && $newNodes !== []);

            if ($replaced) {
                $lost = array_values(array_diff(self::nodeNames($oldNodes), self::nodeNames($newNodes)));
                $this->add('flow_replaced', '「'.$formName.'」的审批整条换成：'.$newChain,
                    $lost === [] ? null : '原来的「'.implode('」「', $lost).'」'.(count($lost) > 1 ? '这几步' : '这一步').'会没有（原来是：'.$oldChain.'）',
                    $formName, [$formName, ...self::nodeNames($newNodes)]);
                $this->chains[$key] = $newChain;

                continue;
            }

            $this->nodeChanges($key, $formName, $oldNodes, $newNodes, $after);

            if ($oldChain !== $newChain) {
                $this->chains[$key] = $newChain;
            }
        }
    }

    /**
     * @param  list<array>  $old
     * @param  list<array>  $new
     */
    private function nodeChanges(string $formKey, string $formName, array $old, array $new, Blueprint $after): void
    {
        $oldById = self::flat($old);
        $newById = self::flat($new);
        $inNewBranch = [];

        foreach ($newById as $id => $node) {
            $name = (string) ($node['name'] ?? $id);

            if (! isset($oldById[$id]) && ($node['type'] ?? '') === 'condition') {
                // W3：条件分支（「超过一万要老板批」）
                $branches = array_values(array_filter(is_array($node['branches'] ?? null) ? $node['branches'] : [], static fn ($b): bool => is_array($b) && ! ($b['isDefault'] ?? false)));
                $parts = array_map(static fn (array $b): string => '「'.($b['name'] ?? '').'」时多走'
                    .implode('→', array_map(static fn (array $c): string => '「'.($c['name'] ?? '').'」（'.self::who($c).'）', is_array($b['children'] ?? null) ? $b['children'] : [])), $branches);
                $children = [];
                foreach ($branches as $b) {
                    foreach (is_array($b['children'] ?? null) ? $b['children'] : [] as $c) {
                        $children[] = $c;
                        $inNewBranch[(string) ($c['id'] ?? '')] = true;
                    }
                }
                $this->add('branch_added', '「'.$formName.'」的审批加了条件分支：'.implode('；', $parts).'，其它情况照常往下走', null, $formName,
                    [$formName, $name, ...array_map(static fn (array $b): string => (string) ($b['name'] ?? ''), $branches), ...self::nodeNames($children)]);

                continue;
            }

            // 新分支里的步骤已经随分支一起说过
            if (! isset($oldById[$id]) && isset($inNewBranch[(string) $id])) {
                continue;
            }

            if (! isset($oldById[$id])) {
                $pos = self::positionText($new, $id);
                $editable = self::permLabels($node, 'editable');
                $this->add('node_added', '「'.$formName.'」的审批加了一步「'.$name.'」（'.self::who($node).'）'.$pos
                    .($editable !== [] ? '，这一步可以填：'.implode('、', $editable) : ''), null, $formName, [$formName, $name],
                    ['scope' => 'node', 'formKey' => $formKey, 'ref' => $name, 'nodeId' => (string) $id, 'attr' => 'present', 'value' => true, 'label' => $name]);

                continue;
            }

            $was = $oldById[$id];
            $oldName = (string) ($was['name'] ?? $id);

            if ($oldName !== $name) {
                $this->add('node_renamed', '「'.$formName.'」审批的「'.$oldName.'」改名为「'.$name.'」', null, $formName, [$formName, $oldName, $name]);
            }

            if (($node['type'] ?? '') === 'approval' && self::who($was) !== self::who($node)) {
                $this->add('node_approver', '「'.$formName.'」审批的「'.$name.'」改由'.self::who($node).'审', null, $formName, [$formName, $name, self::who($node)],
                    ['scope' => 'node', 'formKey' => $formKey, 'ref' => $name, 'nodeId' => (string) $id, 'attr' => 'approver', 'value' => self::who($node), 'label' => $name]);
            }

            if (self::fieldPerms($was) !== self::fieldPerms($node)) {
                $editable = self::permLabels($node, 'editable');
                $hidden = self::permLabels($node, 'hidden');
                $text = '「'.$formName.'」审批的「'.$name.'」这一步'
                    .($editable !== [] ? '可以填：'.implode('、', $editable) : '不能填任何项')
                    .($hidden !== [] ? '；看不到：'.implode('、', $hidden) : '');
                $this->add('node_fields', $text, null, $formName, [$formName, $name, ...$editable, ...$hidden],
                    ['scope' => 'node', 'formKey' => $formKey, 'ref' => $name, 'nodeId' => (string) $id, 'attr' => 'fields', 'value' => $editable, 'label' => $name]);
            }

            // W3：抄送、手写签名
            if (($node['type'] ?? '') === 'approval' && self::ccOf($was) !== self::ccOf($node)) {
                $cc = self::ccOf($node);
                $this->add('node_cc', '「'.$formName.'」审批到「'.$name.'」时'.($cc === '' ? '不再抄送' : '抄送给'.$cc), null, $formName, [$formName, $name]);
            }

            if (($node['type'] ?? '') === 'approval' && (bool) ($was['signature']['enabled'] ?? false) !== (bool) ($node['signature']['enabled'] ?? false)) {
                $this->add('node_signature', '「'.$formName.'」审批的「'.$name.'」'.(($node['signature']['enabled'] ?? false) ? '要手写签名' : '不再要手写签名'), null, $formName, [$formName, $name]);
            }

            if (self::rollback($was) !== self::rollback($node)) {
                $this->add('node_rollback', '「'.$formName.'」审批的「'.$name.'」'.(self::rollback($node) ? '可以退回上一步重做' : '不再能退回'), null, $formName, [$formName, $name]);
            }
        }

        foreach ($oldById as $id => $node) {
            if (isset($newById[$id])) {
                continue;
            }

            $name = (string) ($node['name'] ?? $id);
            $this->add('node_removed', '「'.$formName.'」的审批去掉了「'.$name.'」这一步', '「'.$formName.'」审批里「'.$name.'」（'.self::who($node).'）这一步', $formName, [$formName, $name], null, (string) $id);
        }

        // 都还在、只是先后变了
        $common = array_values(array_intersect(array_keys(self::flat($old, true)), array_keys(self::flat($new, true))));
        $oldOrder = array_values(array_intersect(array_keys(self::flat($old, true)), $common));
        $newOrder = array_values(array_intersect(array_keys(self::flat($new, true)), $common));

        if ($oldOrder !== $newOrder) {
            $this->add('node_moved', '「'.$formName.'」的审批顺序调整为：'.self::chain($new), null, $formName, [$formName, ...self::nodeNames($new)]);
        }
    }

    // ---------- 报表、打印 ----------

    private function dataFlows(Blueprint $before, Blueprint $after): void
    {
        $old = array_column($before->dataFlows(), null, 'pattern_code');
        $new = array_column($after->dataFlows(), null, 'pattern_code');

        foreach ($new as $code => $flow) {
            $name = (string) ($flow['name'] ?? $code);

            // W2：说清楚这张报表现在算什么（按哪几项分组、算哪几个数）；方案对账（Ops\ReportCoverage）从这句话里认分组项和度量
            $summary = \App\Domain\Generation\Artifacts\ReportSpec::summary($flow);

            if (! isset($old[$code])) {
                $this->add('data_flow_added', '加了统计报表「'.$name.'」（按'.self::schedule((string) ($flow['schedule'] ?? '')).'自动汇总「'.($flow['form_name'] ?? '').'」的数据'.($summary !== '' ? '：'.$summary : '').'）', null, $name, [$name, (string) ($flow['form_name'] ?? '')]);
            } elseif ($old[$code] != $flow) {
                $this->add('data_flow_changed', '统计报表「'.$name.'」重新设置了'.($summary !== '' ? '，现在'.$summary : ''), null, $name, [$name]);
            }
        }

        $columns = $after->columnsByKey();

        foreach ($old as $code => $flow) {
            if (! isset($new[$code])) {
                $name = (string) ($flow['name'] ?? $code);
                $source = (string) ($flow['__columnKey'] ?? '');

                if ($source !== '' && ! isset($columns[$source])) {
                    // 数据来源那张单据删了，报表跟着走：丢失算在单据头上，不再单独问
                    $this->add('data_flow_removed', '统计报表「'.$name.'」的数据来源删了，报表也一起删了', null, $name, [$name], null, (string) $code);

                    continue;
                }

                $this->add('data_flow_removed', '删除了统计报表「'.$name.'」', '统计报表「'.$name.'」和它对应的统计页面', $name, [$name], null, (string) $code);
            }
        }
    }

    /**
     * 复测 D4 · N5：拆表、挪字段时，报表、驾驶舱用到的那几项跟着没了。以前确认卡只列字段，报表「各小区维修时长排名」
     * 在流水线里被整张删掉、「派单与完工统计」少了一列，确认卡和回复都没提。
     * 这里按「表单还在、但报表 / 驾驶舱用到的填写项没了」找出来，算丢失项（要确认）：
     *  - 排名报表、或分组用的那一项没了：整张报表会删掉（连同统计页面）；
     *  - 只是被统计的那一项没了：报表会少掉按它算的那几列；
     *  - 驾驶舱里绑着这一项的那一块：会没有数据、被去掉。
     */
    private function cascades(Blueprint $before, Blueprint $after): void
    {
        $removed = [];

        foreach ($after->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $old = $before->findColumn($key) !== null ? $before->fields($key) : [];

            if ($old === []) {
                continue;
            }

            $alive = [];
            foreach ($after->fields($key) as $field) {
                $alive[(string) ($field['code'] ?? '')] = true;
                $alive[(string) ($field['id'] ?? '')] = true;
            }

            foreach ($old as $field) {
                $code = (string) ($field['code'] ?? '');
                $id = (string) ($field['id'] ?? '');

                if (($code !== '' && ! isset($alive[$code])) || ($code === '' && $id !== '' && ! isset($alive[$id]))) {
                    foreach (array_filter([$code, $id]) as $ref) {
                        $removed[$key][$ref] = (string) ($field['label'] ?? $ref);
                    }
                }
            }
        }

        if ($removed === []) {
            return;
        }

        $alreadyGone = [];
        foreach ($this->items as $item) {
            if ($item['kind'] === 'data_flow_removed') {
                $alreadyGone[$item['ref']] = true;
            }
        }

        foreach ($after->dataFlows() as $flow) {
            $code = (string) ($flow['pattern_code'] ?? '');
            $formKey = (string) ($flow['__columnKey'] ?? '');

            if ($code === '' || isset($alreadyGone[$code]) || ! isset($removed[$formKey])) {
                continue;
            }

            $gone = [];
            foreach (self::flowSlots($flow) as $slot => $ref) {
                if (isset($removed[$formKey][$ref])) {
                    $gone[$slot] = $removed[$formKey][$ref];
                }
            }

            if ($gone === []) {
                continue;
            }

            $name = (string) ($flow['name'] ?? $code);
            $labels = '「'.implode('」「', array_values(array_unique($gone))).'」';
            $whole = str_starts_with($code, 'rank_') || isset($gone['category']) || count($gone) >= count(self::flowSlots($flow));

            if ($whole) {
                $this->add('data_flow_cascade', '统计报表「'.$name.'」用到的'.$labels.'不在「'.self::formName($after, $formKey).'」上了，这张报表会跟着删掉',
                    '统计报表「'.$name.'」（用到的'.$labels.'没了）整张会删掉，连同它的统计页面', $name, [$name], null, $code);
            } else {
                $this->add('data_flow_cascade', '统计报表「'.$name.'」里按'.$labels.'算的那几列会去掉',
                    '统计报表「'.$name.'」里按'.$labels.'算的那几列会去掉', $name, [$name], null, $code);
            }
        }

        // W1：按改之前的看板看 —— 用到的字段被删的组件，补丁器的 prunePages 已经把它拿掉了，看改之后的就漏了
        foreach ($before->dashboards() as $dashboard) {
            $board = (string) ($dashboard['name'] ?? '驾驶舱');

            foreach (is_array($dashboard['widgets'] ?? null) ? $dashboard['widgets'] : [] as $widget) {
                $formKey = (string) ($widget['column_key'] ?? '');

                if (! is_array($widget) || ! isset($removed[$formKey])) {
                    continue;
                }

                $refs = array_filter([(string) ($widget['metric']['code'] ?? ''), (string) ($widget['dimension']['code'] ?? '')]);
                $hit = array_values(array_intersect_key($removed[$formKey], array_flip($refs)));

                if ($hit === []) {
                    continue;
                }

                $title = (string) ($widget['title'] ?? $hit[0]);
                $this->add('dashboard_cascade', '「'.$board.'」里的「'.$title.'」这一块会去掉（用到的「'.$hit[0].'」没了）',
                    '「'.$board.'」里的「'.$title.'」这一块（用到的「'.$hit[0].'」没了）', $board, [$board, $title], null, $formKey.'#'.$title);
            }
        }
    }

    /** @return array<string, string> 报表用到的填写项：槽位 => 字段 code */
    private static function flowSlots(array $flow): array
    {
        $out = [];

        foreach (is_array($flow['params']['slotFieldKeys'] ?? null) ? $flow['params']['slotFieldKeys'] : [] as $slot => $ref) {
            if (is_string($ref) && $ref !== '') {
                $out[(string) $slot] = $ref;
            }
        }

        foreach (is_array($flow['slots'] ?? null) ? $flow['slots'] : [] as $slot => $def) {
            if (! isset($out[(string) $slot]) && is_array($def) && is_string($def['code'] ?? null) && $def['code'] !== '') {
                $out[(string) $slot] = $def['code'];
            }
        }

        return $out;
    }

    /** 默认值：空串、空数组、null 都算「没有」，有的话说成一句话 */
    private static function defaultOf(array $field): ?string
    {
        foreach ([$field['specialSettings']['defaultValue'] ?? null, $field['defaultValue'] ?? null] as $value) {
            $text = self::plainValue($value);

            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }

    private static function plainValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '是' : '';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }
        if (is_array($value)) {
            $parts = array_values(array_filter(array_map(static fn ($v): string => is_array($v) ? (string) ($v['label'] ?? $v['name'] ?? $v['value'] ?? '') : self::plainValue($v), $value), static fn (string $s): bool => trim($s) !== ''));

            return implode('、', $parts);
        }

        return '';
    }

    private static function isMemberType(string $type): bool
    {
        return in_array($type, ['member_picker', 'member_multi', 'member'], true);
    }

    private function prints(Blueprint $before, Blueprint $after): void
    {
        $old = array_column($before->printTemplates(), null, '__columnKey');

        foreach ($after->printTemplates() as $template) {
            $key = (string) ($template['__columnKey'] ?? '');

            if (! isset($old[$key]) || $old[$key] != $template) {
                $name = self::formName($after, $key);
                $this->add('print', '「'.$name.'」的打印样式'.(isset($old[$key]) ? '重新做了' : '做好了').self::printDetail($old[$key] ?? null, $template), null, $name, [$name]);
            }
        }
    }

    // ---------- 工具 ----------

    private function add(string $kind, string $text, ?string $loss, string $form, array $names, ?array $lock = null, string $ref = ''): void
    {
        $this->items[] = [
            'ref' => $ref,
            'kind' => $kind,
            'text' => $text,
            'loss' => $loss,
            'form' => $form,
            'names' => array_values(array_filter(array_unique($names), static fn ($n): bool => is_string($n) && $n !== '')),
            'lock' => $lock,
        ];
    }

    public static function formName(Blueprint $blueprint, string $key): string
    {
        return (string) ($blueprint->findColumn($key)['name'] ?? $key);
    }

    public static function flowOf(Blueprint $blueprint, string $formKey): ?array
    {
        foreach ($blueprint->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') === $formKey) {
                return $flow;
            }
        }

        return null;
    }

    /**
     * 审批节点。换了骨架、节点还没展开时，按骨架先展开一遍看看会变成什么样 —— 实测里「换版式」把整条链冲掉，
     * 就是因为改的那一刻节点是空的，谁也看不出后面会展开成「部门主管 → 二级主管」。
     *
     * @return list<array>
     */
    public static function nodesOf(?array $flow, Blueprint $blueprint, string $formKey, ?PatternCatalog $patterns): array
    {
        if ($flow === null) {
            return [];
        }

        $nodes = $flow['flow']['nodes'] ?? [];

        if (is_array($nodes) && $nodes !== []) {
            return array_values($nodes);
        }

        $pattern = $patterns?->approval((string) ($flow['pattern_code'] ?? ''));

        if ($pattern === null) {
            return [];
        }

        try {
            $built = (new ApprovalFlowBuilder)->build($pattern, is_array($flow['params'] ?? null) ? $flow['params'] : [], $blueprint->fields($formKey), self::formName($blueprint, $formKey));

            return \App\Domain\Generation\Followthrough\StepDefaults::preview($blueprint, $formKey, array_values($built['flow']['nodes'] ?? []));
        } catch (Throwable) {
            return [];
        }
    }

    /** @param list<array> $nodes */
    public static function chain(array $nodes): string
    {
        $parts = [];

        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'condition') {
                $branches = [];

                foreach ($node['branches'] ?? [] as $branch) {
                    $branches[] = ($branch['name'] ?? '分支').'：'.(self::chain($branch['children'] ?? []) ?: '直接通过');
                }

                $parts[] = '按条件分开走（'.implode('；', $branches).'）';

                continue;
            }

            $parts[] = ($node['name'] ?? '审批').'（'.self::who($node).'）';
        }

        return implode(' → ', $parts);
    }

    /** 审批人用业务话怎么说 */
    public static function who(array $node): string
    {
        $approver = is_array($node['approver'] ?? null) ? $node['approver'] : [];

        return match ((string) ($approver['mode'] ?? '')) {
            'deptLeader' => ((int) ($approver['deptLeaderLevel'] ?? 1)) <= 1 ? '提交人的直属上级' : '提交人的第 '.(int) $approver['deptLeaderLevel'].' 级上级',
            'memberField' => '单子上填的「'.($approver['memberFieldLabel'] ?? '').'」',
            'initiator' => '提交人自己',
            'member' => \App\Domain\Composer\MentionApprover::describe($approver),
            default => '审批人',
        };
    }

    /** @param list<array> $nodes  @return list<string> */
    public static function nodeNames(array $nodes): array
    {
        return array_values(array_map(static fn (array $n): string => (string) ($n['name'] ?? ''), self::flat($nodes)));
    }

    /**
     * @param  list<array>  $nodes
     * @return array<string, array>
     */
    public static function flat(array $nodes, bool $topOnly = false): array
    {
        $out = [];

        foreach ($nodes as $node) {
            $out[(string) ($node['id'] ?? '')] = $node;

            if ($topOnly) {
                continue;
            }

            foreach ($node['branches'] ?? [] as $branch) {
                $out += self::flat($branch['children'] ?? []);
            }
        }

        return $out;
    }

    private static function positionText(array $nodes, string $id): string
    {
        $ids = array_keys(self::flat($nodes, true));
        $at = array_search($id, $ids, true);

        if ($at === false) {
            return '';
        }

        if ($at === 0) {
            return '，放在最前面';
        }

        $prev = self::flat($nodes, true)[$ids[$at - 1]]['name'] ?? '';

        return '，放在「'.$prev.'」之后';
    }

    /** @return array<string, string> */
    private static function fieldPerms(array $node): array
    {
        $out = [];

        foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
            if (is_array($perm) && ($perm['fieldId'] ?? '') !== '') {
                $out[(string) $perm['fieldId']] = (string) ($perm['visibility'] ?? 'readonly');
            }
        }

        ksort($out);

        return $out;
    }

    /** @return list<string> */
    private static function permLabels(array $node, string $visibility): array
    {
        $out = [];

        foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
            if (is_array($perm) && ($perm['visibility'] ?? '') === $visibility) {
                $out[] = (string) ($perm['label'] ?? $perm['fieldId'] ?? '');
            }
        }

        return $out;
    }

    /** W3：打印改了哪儿（签字栏、明细表格、标题），让对账和回复说得出具体的 */
    private static function printDetail(?array $old, array $new): string
    {
        $o = is_array($old['params'] ?? null) ? $old['params'] : [];
        $n = is_array($new['params'] ?? null) ? $new['params'] : [];
        $bits = [];

        $sign = array_values(array_map('strval', (array) ($n['signatureLabels'] ?? [])));
        if ($sign !== [] && $sign !== array_values(array_map('strval', (array) ($o['signatureLabels'] ?? [])))) {
            $bits[] = '底下签字栏：'.implode('、', $sign);
        } elseif ($old === null || ($o['signatureLabels'] ?? null) !== ($n['signatureLabels'] ?? null)) {
            // 骨架自带的签字行
            foreach ((array) ($new['data']['cells'] ?? []) as $row) {
                $labels = [];
                foreach ((array) $row as $cell) {
                    $v = is_array($cell) ? (string) ($cell['value'] ?? '') : '';
                    if (preg_match('/^(.{1,10}(人|签字|签名|负责|领导|主任|经理|员))：$/u', $v, $m) === 1) {
                        $labels[] = $m[1];
                    }
                }
                if (count($labels) >= 2 && $old === null) {
                    $bits[] = '底下签字栏：'.implode('、', $labels);
                    break;
                }
            }
        }

        if (($n['subformFieldKey'] ?? null) !== null && (($o['subformFieldKey'] ?? null) !== ($n['subformFieldKey'] ?? null) || $old === null)) {
            $bits[] = '明细打成表格';
        }

        if (($n['titleText'] ?? null) !== ($o['titleText'] ?? null) && is_string($n['titleText'] ?? null) && $old !== null) {
            $bits[] = '标题改成「'.$n['titleText'].'」';
        }

        return $bits === [] ? '' : '（'.implode('；', $bits).'）';
    }

    /** 抄送给谁；没设抄送（来源是空的指定成员）返回空串 */
    private static function ccOf(array $node): string
    {
        $cc = is_array($node['cc'] ?? null) ? $node['cc'] : [];
        $mode = (string) ($cc['mode'] ?? '');

        if ($mode === '' || ($mode === 'member' && ($cc['members'] ?? []) === [])) {
            return '';
        }

        return self::who(['approver' => $cc]);
    }

    private static function rollback(array $node): bool
    {
        foreach (is_array($node['buttons'] ?? null) ? $node['buttons'] : [] as $button) {
            if (is_array($button) && ($button['key'] ?? '') === 'rollback') {
                return (bool) ($button['enabled'] ?? false);
            }
        }

        return false;
    }

    /** @param array<string, array> $byId */
    private static function parentLabel(array $byId, array $field): string
    {
        $parentId = $field['parentId'] ?? null;

        return $parentId === null ? '' : (string) ($byId[(string) $parentId]['label'] ?? '');
    }

    /** @param array<string, array> $byId  @return list<string> */
    private static function childLabels(array $byId, string $parentId): array
    {
        $out = [];

        foreach ($byId as $field) {
            if ((string) ($field['parentId'] ?? '') === $parentId) {
                $out[] = (string) ($field['label'] ?? '');
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function optionList(array $field): array
    {
        $options = $field['specialSettings']['options'] ?? null;

        return is_array($options) ? array_values(array_map(static fn ($o): string => (string) (is_array($o) ? ($o['label'] ?? '') : $o), $options)) : [];
    }

    private static function optionsText(array $field, string $lead = '，可选：'): string
    {
        if (! FieldTypeVocabulary::supportsOptions((string) ($field['type'] ?? ''))) {
            return '';
        }

        $options = self::optionList($field);

        if ($options === []) {
            return $lead === '，可选：' ? '' : $lead.'（还没有选项）';
        }

        return $lead.implode('、', array_slice($options, 0, 8)).(count($options) > 8 ? ' 等 '.count($options).' 个' : '');
    }

    private static function schedule(string $schedule): string
    {
        return match (true) {
            str_starts_with($schedule, 'monthly') => '每月',
            str_starts_with($schedule, 'weekly') => '每周',
            str_starts_with($schedule, 'hourly') => '每小时',
            default => '每天',
        };
    }
}
