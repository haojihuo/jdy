<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Modify\Ops\DocRuleOps;

/**
 * 直接修改（quick_edit）这条路改完以后，回复要和实际改动一一对上（复测 D4 · N2 / N3 / N7）。
 *
 * ExecutionReport 只按 ChangeDiff 列「这次实际改了」，再对平台能力（提醒、公式…）说做不到。下面这几样它管不到：
 *  - 选中驾驶舱说「颜色多样一点」：以前一个字没提，自检还说「对上了」（N2）；W1 之后看板能改，没改到看板时才补怎么改；
 *  - 客户没提的改动：给单子加了必填的「完工说明」（建单时就得填），还说「和您说的对上了」（N2）；
 *  - 把只算用料的「用料总金额」改名成「总费用」，公式里没有人工费（N3）；
 *  - 自动算的项被设成「这一步能填」（补丁器改成了只能看），回复第一句却列着它（N7）；
 *  - 没改结构时说「师傅接单时自己填上就行」，其实那一步填不了、总费用是自动算的（N3）。
 *
 * 纯规则、不调模型。做不到的、没提就改了的都进对账结果（audit.unmet），流水线检查完不会再说「对上了」。
 */
final class ModifyHonesty
{
    /** 新加的项设成必填，用户这句话里得说过「必填」这类话 */
    private const SAID_REQUIRED = '/(必填|必须(要)?(填|写|拍|传|选)|一定要(填|写|拍|传|选)|不填不让|不能不填|不填交不了|不拍交不了)/u';

    /** 用户在要「加」东西 */
    private const ADD_VERBS = '/(加|添|增|补上|补一|新建|多一个|多个|再来|要有|得有|需要有)/u';

    /**
     * 改完之后还要补的话。
     *
     * @param  array<string, mixed>  $selection
     * @param  list<array{level?: string, code?: string, message?: string}>  $notes  补丁器的记录
     * @return array{unmet: list<string>, info: list<string>}
     */
    public static function review(Blueprint $before, Blueprint $after, ChangeDiff $diff, string $instruction, array $selection = [], array $notes = []): array
    {
        $unmet = [];
        $info = [];

        // W1：看板能在对话里改了。这一轮动了看板就不再补「怎么改看板」那段；一处没动才补
        if (ProposalService::asksForStyling($instruction) && ! Ops\DashboardDiff::touched($before, $after)) {
            $unmet[] = ProposalService::STYLING_NOTE;
        }

        $onPage = self::selectsPage($before, $selection);
        $askedAdd = preg_match(self::ADD_VERBS, $instruction) === 1;
        // F5（HK5 H3）：这次新配 / 改过的生成规则用到的项（要把「问题描述」带过去，就得在目标单上加一处来接）
        $carriers = self::ruleCarriers($before, $after);

        foreach ($diff->items as $item) {
            if ($item['kind'] !== 'field_added') {
                continue;
            }

            $form = (string) ($item['names'][0] ?? '');
            $label = (string) ($item['lock']['label'] ?? end($item['names']));
            $field = self::fieldIn($after, (string) ($item['lock']['formKey'] ?? ''), (string) ($item['lock']['ref'] ?? ''));
            $mentioned = RequirementLocks::mentions($instruction, $label) || ChangeGuard::mentionsLoosely($instruction, $label);

            // F5（HK5 H3）：为了接住他要带过去的内容才加的，是做到他要求的必要一步，不算「没提到、顺带加的」
            if (! $mentioned && isset($carriers[(string) ($item['lock']['formKey'] ?? '').':'.(string) ($item['lock']['ref'] ?? '')])) {
                $info[] = '「'.$form.'」加了「'.$label.'」，用来接住要带过去的内容（生成规则会把内容填进这里）。';

                continue;
            }

            if (! $mentioned && ($onPage || ! $askedAdd)) {
                // 复测 F12（HK12 阻塞②）：多做的不是没做到——只当提示说，不进「没做到的」，也不让状态行说「不能算改好了」
                $info[] = '「'.$form.'」加了「'.$label.'」，这一项您没提到，是我顺带加的'.(self::feedsFormula($after, (string) ($item['lock']['formKey'] ?? ''), $label) ? '（用来算您要的那一项）' : '').'；不要的话说一声就去掉。';

                continue;
            }

            // 复测 F20（HK20 · S-2）：审批这一步取的是单子上的这个人（按人员项审）——程序为了这一步不被跳过才设成必填，
            // 是做到客户要求的必要一步：只说明一句，不进「没做到」，也不劝客户改成选填（改了这一步空着就会被跳过）
            if (($field['required'] ?? false) === true && preg_match(self::SAID_REQUIRED, $instruction) !== 1
                && self::approverField($after, (string) ($item['lock']['formKey'] ?? ''), (string) ($field['id'] ?? ($item['lock']['ref'] ?? '')), $label)) {
                $info[] = '「'.$form.'」新加的「'.$label.'」设成了必填：审批这一步就是由这里填的人来审，空着的话平台会自动跳过这一步（等于没人审就通过），所以设成了必填。';

                continue;
            }

            if (($field['required'] ?? false) === true && preg_match(self::SAID_REQUIRED, $instruction) !== 1) {
                $unmet[] = '「'.$form.'」新加的「'.$label.'」设成了必填，您没说要必填：以后建这张单子时就得先填它。不需要的话说一声，我改成选填。';
            }
        }

        foreach (self::formulaRenames($before, $after, $diff, $instruction) as [$line, $mismatch]) {
            if ($mismatch) {
                $unmet[] = $line;
            } else {
                $info[] = $line;
            }
        }

        foreach ($notes as $note) {
            if (($note['code'] ?? '') === 'modify.node_field_not_editable') {
                $info[] = trim((string) ($note['message'] ?? ''));
            }
            // F5（HK5 H5）：生成规则里没带成的项照实列进「没做到的」
            if (($note['code'] ?? '') === DocRuleOps::SKIPPED) {
                $unmet[] = trim((string) ($note['message'] ?? ''));
            }
        }

        // 复测 F19（HK19 · S-A6）：这次改了审批的那张单，按客户这句话逐档重核（缺人、顺序反了、同一个人审两次、「X 以内仍由 Y 一人审」多了人）
        $changed = [];
        $flowsOf = static function (Blueprint $bp): array {
            $m = [];
            foreach ($bp->approvalFlows() as $f) {
                $m[(string) ($f['__columnKey'] ?? '')] = json_encode($f['flow']['nodes'] ?? []);
            }

            return $m;
        };
        $was = $flowsOf($before);
        foreach ($flowsOf($after) as $k => $j) {
            if ($k !== '' && ($was[$k] ?? null) !== null && $was[$k] !== $j) {
                $changed[] = $k;
            }
        }
        if (count($changed) === 1) {
            foreach (\App\Domain\Generation\Followthrough\TierPaths::problems($after, $changed[0], [$instruction]) as $line) {
                $unmet[] = '审批分档和说好的对不上：'.$line.'。';
            }
        }

        // 复测 F22（HK22 · 审批不可绕过）：这句话点名的审批要求要落在点名的那张单上；这次新出现的审批人带值 / 不必填 / 默认本人照实说
        foreach (\App\Domain\Generation\Followthrough\ApprovalGuard::lines($after, $instruction, $before) as $line) {
            $unmet[] = $line;
        }

        return ['unmet' => array_values(array_unique(array_filter($unmet))), 'info' => array_values(array_unique(array_filter($info)))];
    }

    /** 复测 F20（HK20 · S-2）：这一项是不是某一步审批「按人员项找审批人」用的那个人员项 */
    private static function approverField(Blueprint $bp, string $formKey, string $fieldId, string $label): bool
    {
        foreach ($bp->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') !== $formKey) {
                continue;
            }
            foreach (\App\Domain\Generation\Followthrough\ApprovalWish::approvalNodes(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
                $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];
                if (! is_array($node) || ($node['type'] ?? '') !== 'approval' || (string) ($a['mode'] ?? '') !== 'memberField') {
                    continue;
                }
                if (($fieldId !== '' && in_array($fieldId, [(string) ($a['memberFieldId'] ?? ''), (string) ($a['memberFieldCode'] ?? '')], true))
                    || ($label !== '' && (string) ($a['memberFieldLabel'] ?? '') === $label)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 这一项被同一张单据上别的项的公式引用（为了算别的项加的辅助列） */
    private static function feedsFormula(Blueprint $after, string $formKey, string $label): bool
    {
        if ($formKey === '' || $label === '') {
            return false;
        }
        foreach ($after->fields($formKey) as $f) {
            if (str_contains(FormulaChain::formulaOf($f), $label.']')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 模型自己那句开头能不能用：它列的「这一步能填」和实际对不上（少列、或者列了被改成只能看的项），就不用。
     *
     * @param  list<array{level?: string, code?: string, message?: string}>  $notes
     */
    public static function leadMatches(string $lead, ChangeDiff $diff, array $notes = []): bool
    {
        $lead = trim($lead);

        if ($lead === '') {
            return true;
        }

        foreach ($notes as $note) {
            if (($note['code'] ?? '') === 'modify.node_field_not_editable'
                && preg_match('/「([^」]+)」/u', (string) ($note['message'] ?? ''), $m) === 1 && str_contains($lead, $m[1])) {
                return false;
            }
        }

        foreach ($diff->items as $item) {
            if ($item['kind'] !== 'node_fields') {
                continue;
            }

            $editable = array_values(array_filter(array_map('strval', is_array($item['lock']['value'] ?? null) ? $item['lock']['value'] : [])));
            $said = array_filter($editable, static fn (string $l): bool => $l !== '' && str_contains($lead, $l));

            if ($said !== [] && count($said) < count($editable)) {
                return false;
            }
        }

        return true;
    }

    /**
     * F5（HK5 H3）：这次新加或改过的生成规则里，映射 / 明细 / 条件用到的项（来源和目标都算），键是「表单 key:项 id」。
     *
     * @return array<string, true>
     */
    public static function ruleCarriers(Blueprint $before, Blueprint $after): array
    {
        $old = [];
        foreach (\App\Domain\Generation\DocRules\DocRules::all($before) as $rule) {
            $old[(string) ($rule['key'] ?? '')] = json_encode($rule);
        }

        $ids = [];
        foreach (\App\Domain\Generation\DocRules\DocRules::all($after) as $rule) {
            if (($old[(string) ($rule['key'] ?? '')] ?? null) === json_encode($rule)) {
                continue;
            }
            // 复测 F8 · #87：项 id 在不同表单里会重（都是 f1、f2…），按「表单 key:项 id」记；target 是目标单的项，其余是来源单的项
            $forms = ['target' => (string) ($rule['target'] ?? ''), 'source' => (string) ($rule['source'] ?? '')];
            $parts = array_intersect_key($rule, ['mappings' => 1, 'subforms' => 1, 'conditions' => 1, 'row_subform' => 1]);
            array_walk_recursive($parts, static function ($value, $key) use (&$ids, $forms): void {
                if (is_string($value) && $value !== '' && in_array($key, ['target', 'source', 'field', 'row_subform'], true)) {
                    $ids[($key === 'target' ? $forms['target'] : $forms['source']).':'.$value] = true;
                }
            });
        }

        return $ids;
    }

    /** 把补充的话放进回复：没做到的并进「没做到的」，其余放在撤回提示前面 */
    public static function withLines(string $reply, array $unmet, array $info = []): string
    {
        if ($unmet === [] && $info === []) {
            return $reply;
        }

        $hint = ExecutionReport::UNDO_HINT;
        $at = mb_strpos($reply, $hint);
        $head = rtrim($at === false ? $reply : mb_substr($reply, 0, $at));
        $tail = $at === false ? '' : $hint;

        if ($unmet !== []) {
            $block = implode("\n", array_map(static fn (string $l): string => '- '.$l, $unmet));
            $head .= str_contains($head, "\n没做到的：\n") ? "\n".$block : "\n\n没做到的：\n".$block;
        }

        // 复测 F12（HK12 实测）：提示（「顺带加的」）以前插在「没做到的」列表中间，看着像没做到的一条；放到列表后面单独一段
        if ($info !== []) {
            $head .= (str_contains($head, "\n没做到的：\n") ? "\n\n" : "\n").implode("\n", $info);
        }

        return trim($head.($tail !== '' ? "\n\n".$tail : ''));
    }

    /**
     * 没改结构、回复里说「谁谁填上就行」：拿系统现在的样子核对。自动算的项谁都填不了；审批那一步没开的项那一步的人填不了。
     *
     * @return list<string> 要更正的话，空 = 说得没错（或者没在说谁来填）
     */
    public static function fillCorrections(string $reply, Blueprint $current): array
    {
        if (preg_match('/填/u', $reply) !== 1) {
            return [];
        }

        $out = [];

        foreach ($current->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $formName = (string) ($column['name'] ?? $key);
            $fields = array_values(array_filter($current->fields($key), static fn (array $f): bool => ($f['parentId'] ?? null) === null));
            $named = array_values(array_filter($fields, static fn (array $f): bool => mb_strlen((string) ($f['label'] ?? '')) >= 2 && str_contains($reply, (string) $f['label'])));

            if ($named === []) {
                continue;
            }

            foreach ($named as $field) {
                $label = (string) $field['label'];

                if (BlueprintPatcher::isFormula($field)) {
                    $out[] = '「'.$formName.'」的「'.$label.'」是自动算的（'.self::formulaText($field).'），谁都填不了。';
                } elseif ((bool) ($field['readonly'] ?? false)) {
                    $out[] = '「'.$formName.'」的「'.$label.'」是只读的，谁都填不了。';
                }
            }

            $flow = ChangeDiff::flowOf($current, $key);

            foreach (ChangeDiff::flat(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
                if (($node['type'] ?? '') !== 'approval' || ! self::talksAbout($reply, $node)) {
                    continue;
                }

                $editable = [];
                foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
                    if (is_array($perm) && ($perm['visibility'] ?? '') === 'editable') {
                        $editable[(string) ($perm['fieldId'] ?? '')] = (string) ($perm['label'] ?? '');
                    }
                }

                $cannot = array_values(array_map(
                    static fn (array $f): string => (string) $f['label'],
                    array_filter($named, static fn (array $f): bool => ! isset($editable[(string) ($f['id'] ?? '')]) && ! BlueprintPatcher::computedOrReadonly($f)),
                ));

                if ($cannot !== []) {
                    $name = (string) ($node['name'] ?? '审批');
                    $out[] = '「'.$formName.'」审批的「'.$name.'」这一步现在'.($editable === [] ? '不能填任何项' : '能填：'.implode('、', array_filter($editable)))
                        .'；「'.implode('」「', $cannot).'」不在里面，这一步的人填不了。要的话跟我说「'.$name.'那一步也能填'.$cannot[0].'」。';
                }
            }
        }

        return array_values(array_unique($out));
    }

    // ---------- 内部 ----------

    /** 选中的是驾驶舱 / 统计页 */
    private static function selectsPage(Blueprint $blueprint, array $selection): bool
    {
        if (($selection['kind'] ?? '') !== 'column') {
            return false;
        }

        foreach ((array) ($selection['ids'] ?? []) as $id) {
            $column = is_scalar($id) ? $blueprint->findColumn((string) $id) : null;

            if (in_array((string) ($column['node_type'] ?? ''), ['dashboard', 'aggregate'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function fieldIn(Blueprint $blueprint, string $formKey, string $id): array
    {
        foreach ($blueprint->fields($formKey) as $field) {
            if ((string) ($field['id'] ?? '') === $id) {
                return $field;
            }
        }

        return [];
    }

    /**
     * 自动算的项改了名：算法没变。新名字说的东西（这次新加的项、话里点到的项）不在公式里，就是名不副实。
     *
     * @return list<array{0: string, 1: bool}>  [说法, 是否名不副实]
     */
    private static function formulaRenames(Blueprint $before, Blueprint $after, ChangeDiff $diff, string $instruction): array
    {
        $out = [];
        $added = [];

        foreach ($diff->items as $item) {
            if ($item['kind'] === 'field_added') {
                $added[(string) ($item['lock']['formKey'] ?? '')][] = (string) ($item['lock']['label'] ?? '');
            }
        }

        foreach ($after->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $old = array_column($before->findColumn($key) !== null ? $before->fields($key) : [], null, 'id');

            foreach ($after->fields($key) as $field) {
                $id = (string) ($field['id'] ?? '');
                $was = (string) ($old[$id]['label'] ?? '');
                $now = (string) ($field['label'] ?? '');

                if ($was === '' || $was === $now || ! BlueprintPatcher::isFormula($field)) {
                    continue;
                }

                $formula = self::formulaText($field);
                $missing = [];

                foreach ([...($added[$key] ?? []), ...self::mentionedLabels($after, $key, $instruction)] as $label) {
                    if ($label !== '' && $label !== $now && $label !== $was && ! str_contains($formula, $label)) {
                        $missing[$label] = true;
                    }
                }

                if ($missing !== []) {
                    $out[] = ['「'.$was.'」改名成了「'.$now.'」，但它还是按原来的公式自动算：'.$formula.'，「'.implode('」「', array_keys($missing)).'」不在里面，名字和算出来的数对不上。'
                        .'对话里改不了公式：要么把名字改回「'.$was.'」、另加一个手填的「'.$now.'」，要么告诉我怎么处理。', true];
                } else {
                    $out[] = ['「'.$now.'」（原来叫「'.$was.'」）只是改了名，算法没变，还是：'.$formula.'。', false];
                }
            }
        }

        return $out;
    }

    /** @return list<string> 话里点到全名的、这张单子上有的项 */
    private static function mentionedLabels(Blueprint $blueprint, string $formKey, string $text): array
    {
        $out = [];

        foreach ($blueprint->fields($formKey) as $field) {
            $label = (string) ($field['label'] ?? '');

            // 只认念了全名的：「派单那张」里的「派单」不是在说「派单编号」「派单时间」
            if (mb_strlen($label) >= 2 && mb_strpos($text, $label) !== false) {
                $out[] = $label;
            }
        }

        return $out;
    }

    private static function formulaText(array $field): string
    {
        return trim((string) ($field['specialSettings']['defaultFormulaText'] ?? ''));
    }

    /** 回复在说审批的这一步：步骤名、或者处理人（「维修师傅」→「师傅」） */
    private static function talksAbout(string $reply, array $node): bool
    {
        $name = (string) ($node['name'] ?? '');
        $who = (string) ($node['approver']['memberFieldLabel'] ?? '');
        $hints = array_filter([$name, $who, mb_strlen($who) >= 4 ? mb_substr($who, -2) : '', mb_strlen($name) >= 4 ? mb_substr($name, -2) : '']);

        foreach ($hints as $hint) {
            if (mb_strlen($hint) >= 2 && str_contains($reply, $hint)) {
                return true;
            }
        }

        return false;
    }
}
