<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\Modify\BlueprintPatcher;

/**
 * 首次生成的审批步骤，出厂时就该有的三样（2026-12-25，角色试用实测出来的缺陷）：
 *   1. 该由审批人填的项（审批意见、整改结果、验收结论……）在那一步能填。以前可填项一律为空，平台按只读处理，审批人保存就被拒；
 *   2. 找不到审批人时流程暂停，不悄悄跳过。以前按上级找人的步骤是「跳过」，部门没设负责人时大额单也没人审；
 *   3. 能退回。驳回是流程结束，员工改不了也重交不了；退回给发起人才能改完再交。
 *
 * 只管打了标记（step_defaults）的蓝图，标记只在首次生成时打：以前生成的系统重新展开、对话修改都和原来一样。
 * 「这一步补过没有」看按钮里有没有「退回」这一项（开着关着都算）：客户后来关掉退回、改了可填项，不会被改回去。
 * 纯规则，不调模型。拿不准的不给填，写进提示。
 */
final class StepDefaults
{
    public const MARK = 'step_defaults';

    /** 能交给审批人填的类型：数字、流水号、明细、选数据、人员这些一律不给 */
    private const TYPES = ['input_text', 'textarea', 'rich_text', 'select', 'radio', 'checkbox', 'multi_select', 'date_time', 'attachment', 'image_upload'];

    /** 名字沾上钱、数量、打分的，什么类型都不给 */
    private const NEVER = '/金额|费用|价格|单价|总价|合计|总额|预算|款项|数量|评分|得分|分数|打分|成绩|评级|折扣/u';

    /** 单位外面的人的话，不归审批人写 */
    private const OUTSIDE = '/客户|顾客|甲方|业主|供应商|用户|家长|学员|第三方|政府/u';

    private const APPROVE = '审批|审核|审查|核准|批准|会签|签批';

    private const CHECK = '验收|复查|复验|复核|回访|验证|销号|销项';

    private const FIX = '整改|处理|处置|维修|检修|返工|返修';

    /** 做同一件事的几种说法 */
    private const SAME = ['复查' => '复查|复验|复核', '复验' => '复查|复验|复核', '复核' => '复查|复验|复核', '销号' => '销号|销项', '销项' => '销号|销项',
        '维修' => '维修|检修', '检修' => '维修|检修', '处理' => '处理|处置', '处置' => '处理|处置', '返工' => '返工|返修', '返修' => '返工|返修'];

    private const TAIL = '意见|批示|批注|批语|结论|结果|情况说明|情况|说明|备注|日期|时间|照片|图片|签字|签名';

    /** 提示里最多列几项，多了只说个数 */
    private const LIST = 12;

    public static function on(Blueprint $bp): bool
    {
        return (int) $bp->get(self::MARK, 0) > 0;
    }

    public static function mark(Blueprint $bp): Blueprint
    {
        return $bp->with(self::MARK, 1);
    }

    /**
     * 给还没补过的审批步骤补上三样。没打标记的蓝图原样返回。
     *
     * @param  Blueprint|null  $before  这次改动之前的样子：以前就交给审批人填过的项，客户后来又设成必填的，不再改回去
     * @return array{blueprint: Blueprint, notes: list<array{level: string, code: string, message: string, path: string, hint: null}>}
     */
    public static function apply(Blueprint $bp, ?Blueprint $before = null): array
    {
        if (! self::on($bp)) {
            return ['blueprint' => $bp, 'notes' => []];
        }
        $flows = $bp->approvalFlows();
        $forms = $bp->forms();
        $given = $freed = $unsure = $shared = $heads = [];
        $touched = false;
        foreach ($flows as $i => $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');
            $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
            if (array_filter(ApprovalWish::approvalNodes($nodes), self::fresh(...)) === []) {
                continue;
            }
            $touched = true;
            $name = DocRules::formName($bp, $key);
            $plan = self::plan($bp, $key);
            $now = [];
            $flows[$i]['flow']['nodes'] = self::walk($nodes, static function (array $node) use ($plan, $name, &$given, &$heads, &$now): array {
                if (! self::fresh($node)) {
                    return $node;
                }
                $node = self::rollback(self::pause($node));
                // 已经有人（客户点名、对话里）设过可填项的，照他的
                $give = self::editable($node) === [] ? ($plan['give'][(string) ($node['id'] ?? '')] ?? []) : [];
                if ($give !== []) {
                    $node = self::allow($node, $give);
                    $now += array_fill_keys(array_column($give, 'id'), true);
                    $given[] = "「{$name}」的「{$node['name']}」这一步填".implode('、', array_column($give, 'label'));
                }
                if (($node['approver']['mode'] ?? '') === 'deptLeader') {
                    $heads[] = (string) ($node['name'] ?? '');
                }

                return $node;
            });
            [$fields, $labels] = self::optional((array) ($forms[$key]['fieldSchema'] ?? []), array_diff_key(array_intersect_key($plan['required'], $now), $before === null ? [] : self::allowed($before, $key)));
            if ($labels !== []) {
                $forms[$key]['fieldSchema'] = $fields;
                $freed[] = "「{$name}」的".implode('、', $labels);
            }
            if (array_intersect($plan['shared'], array_intersect_key(array_column($bp->fields($key), 'label', 'id'), $now)) !== []) {
                $shared[] = "「{$name}」的".implode('、', array_map(static fn (string $l): string => "「{$l}」", $plan['shared']));
            }
            foreach ($plan['unsure'] as $u) {
                $unsure[] = "「{$name}」的「{$u['label']}」（{$u['why']}）";
            }
        }
        if (! $touched) {
            return ['blueprint' => $bp, 'notes' => []];
        }

        $notes = [];
        if ($given !== []) {
            $notes[] = self::note('approval.step_fields', '审批人在自己那一步能填的项：'.self::listed($given, '；').'。别的项审批人只能看，不能改。'
                .($shared === [] ? '' : self::listed($shared, '、').'不止一步能填，后一位能看到、也能改前一位写的；想分开写，跟我说给每一步各加一项意见。'));
        }
        if ($freed !== []) {
            $notes[] = self::note('approval.step_fields_optional', self::listed($freed, '；').'，提单时不用填，到审批那一步由审批人填。平台不能强制某一步必填，审批人没填也能点同意，请跟审批人说一声。', ValidationIssue::WARNING);
        }
        if ($unsure !== []) {
            $notes[] = self::note('approval.step_fields_unsure', '这几项看着像审批时才填的，但拿不准归谁填，先没放开，单子提交后没人能改：'.self::listed($unsure, '、').'。要放开就跟我说哪一步填哪一项。', ValidationIssue::WARNING);
        }
        if ($heads !== []) {
            $notes[] = self::note('approval.dept_head_needed', '「'.implode('」「', array_slice(array_values(array_unique($heads)), 0, 6)).'」是按部门负责人找人的。请先到「组织权限 / 内部组织」给每个部门设好负责人；没设的话，单子会停在这一步并通知管理员，不会自动通过。', ValidationIssue::WARNING);
        }
        $notes[] = self::note('approval.step_rollback', '每个审批步骤都能「退回」：默认退给发起人，改完重新提交后从头审；也能退给前面批过的人。点「拒绝」则整张单子结束，不能再改。');

        return ['blueprint' => $bp->with('approval_flows', $flows)->with('forms', $forms), 'notes' => $notes];
    }

    /** 补好并把提示记进蓝图（右侧「生成结果」里看得到）；同一类提示只留最新一条 */
    public static function applyWithNotes(Blueprint $bp, ?Blueprint $before = null): Blueprint
    {
        $r = self::apply($bp, $before);
        if ($r['notes'] === []) {
            return $r['blueprint'];
        }
        $codes = array_column($r['notes'], 'code');
        $old = array_filter((array) $r['blueprint']->get('artifact_notes', []), static fn ($n): bool => ! is_array($n) || ! in_array($n['code'] ?? '', $codes, true));

        return $r['blueprint']->with('artifact_notes', [...array_values($old), ...$r['notes']]);
    }

    /**
     * 只有骨架、当场展开出来的步骤也按同样的规矩补（改动预览用，免得把「重新展开」说成「不再能退回」）。
     *
     * @param  array<int, array>  $nodes
     * @return array<int, array>
     */
    public static function preview(Blueprint $bp, string $formKey, array $nodes): array
    {
        if (! self::on($bp)) {
            return $nodes;
        }
        $bp = $bp->with('approval_flows', [['__columnKey' => $formKey, 'flow' => ['nodes' => $nodes]]]);

        return array_values((array) (self::apply($bp)['blueprint']->approvalFlows()[0]['flow']['nodes'] ?? $nodes));
    }

    // ---------- 检查器用 ----------

    /**
     * 该审批人填、但哪一步都填不了的。
     *
     * @return array{give: array<string, list<array{id: string, label: string}>>, unsure: list<array{id: string, label: string, why: string}>}
     */
    public static function missing(Blueprint $bp, string $formKey): array
    {
        $plan = self::plan($bp, $formKey);
        $has = self::allowed($bp, $formKey);
        $left = static fn (array $list): array => array_values(array_filter($list, static fn (array $f): bool => ! isset($has[$f['id']])));

        return ['give' => array_filter(array_map($left, $plan['give'])), 'unsure' => $left($plan['unsure'])];
    }

    /** 改一张单的每个审批步骤，并记成「改过的」，以后重新展开不冲掉 */
    public static function change(Blueprint $bp, string $formKey, callable $change): Blueprint
    {
        $flows = $bp->approvalFlows();
        foreach ($flows as $i => $flow) {
            if ((string) ($flow['__columnKey'] ?? '') === $formKey && is_array($flow['flow']['nodes'] ?? null)) {
                $flows[$i]['flow']['nodes'] = self::walk($flow['flow']['nodes'], $change);
                $flows[$i]['__frozen'] = true;
            }
        }

        return $bp->with('approval_flows', $flows);
    }

    /** 让审批人能填该填的，同时提单时不再必填 */
    public static function fill(Blueprint $bp, string $formKey): Blueprint
    {
        $give = self::missing($bp, $formKey)['give'];
        if ($give === []) {
            return $bp;
        }
        $required = array_intersect_key(self::plan($bp, $formKey)['required'], array_fill_keys(array_column(array_merge(...array_values($give)), 'id'), true));
        $bp = self::change($bp, $formKey, static fn (array $node): array => isset($give[(string) ($node['id'] ?? '')]) ? self::allow($node, $give[(string) $node['id']]) : $node);
        $forms = $bp->forms();
        $forms[$formKey]['fieldSchema'] = self::optional((array) ($forms[$formKey]['fieldSchema'] ?? []), $required)[0];

        return $bp->with('forms', $forms);
    }

    /** @return array<string, true> 这张单上有哪些项在某一步能填 */
    private static function allowed(Blueprint $bp, string $formKey): array
    {
        $out = [];
        foreach ($bp->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') === $formKey) {
                foreach (ApprovalWish::approvalNodes((array) ($flow['flow']['nodes'] ?? [])) as $node) {
                    $out += array_fill_keys(self::editable($node), true);
                }
            }
        }

        return $out;
    }

    // ---------- 谁填哪几项 ----------

    /**
     * 这张单上哪些项该交给哪一步填。
     *
     * @return array{give: array<string, list<array{id: string, label: string}>>, required: array<string, true>, unsure: list<array{id: string, label: string, why: string}>, shared: list<string>}
     *         give：步骤编号 => 该填的项；required：其中现在提单必填的；unsure：像是审批时填的但没把握；shared：同一张单上不止一步能填的
     */
    public static function plan(Blueprint $bp, string $formKey): array
    {
        $out = ['give' => [], 'required' => [], 'unsure' => [], 'shared' => []];
        $nodes = [];
        foreach ($bp->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') === $formKey) {
                $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
            }
        }
        $steps = array_values(array_filter(ApprovalWish::approvalNodes($nodes), self::plain(...)));
        if ($steps === []) {
            return $out;
        }
        $fields = $bp->fields($formKey);
        $locked = self::locked($fields, $nodes, ApproverFields::ids($bp, $formKey));
        $formName = DocRules::formName($bp, $formKey);
        $paths = self::paths($nodes);

        foreach ($fields as $f) {
            $id = (string) ($f['id'] ?? '');
            $label = trim((string) ($f['label'] ?? ''));
            $duty = $id === '' ? null : self::duty($label);
            if ($duty === null || ($f['parentId'] ?? null) !== null || ! in_array((string) ($f['type'] ?? ''), self::TYPES, true)
                || ($f['visible'] ?? true) === false || preg_match(self::NEVER, $label) === 1
                || BlueprintPatcher::computedOrReadonly($f) || isset($locked[$id])) {
                continue;
            }
            $required = ($f['required'] ?? false) === true;
            $hits = $duty['kind'] === 'approve' ? self::approveSteps($steps, $paths, $duty, $formName) : self::doSteps($steps, $duty, $formName);
            // 没写明是谁的「审批意见」：小额单止于直属上级、大额单还要往上批时，两步都放开——不然最常见的分档审批里它谁也填不了
            $many = $hits !== [] && self::clash($paths, $hits);
            if ($many && ! ($duty['kind'] === 'approve' && $duty['who'] === '')) {
                $out['unsure'][] = ['id' => $id, 'label' => $label, 'why' => '好几步都对得上'];
            } elseif ($hits !== []) {
                foreach ($hits as $step) {
                    $out['give'][$step][] = ['id' => $id, 'label' => $label];
                }
                if ($many) {
                    $out['shared'][] = $label;
                }
                if ($required) {
                    $out['required'][$id] = true;
                }
            } elseif (! $required && ! self::isRecord($formName, $duty)) {
                // 必填的提单时已经有人填了；单子本身就是那件事的记录，也是提单的人写。都不用提
                $out['unsure'][] = ['id' => $id, 'label' => $label, 'why' => '没有对得上的审批步骤'];
            }
        }

        return $out;
    }

    /**
     * 从名字认这一项是谁的事：[谁][做什么][什么]，如「总经理 审批 意见」「整改 结果」「验收人 签字」。认不出返回 null。
     *
     * @return array{kind: string, verb: string, who: string}|null
     */
    private static function duty(string $label): ?array
    {
        $label = (string) preg_replace('/[（(][^（）()]*[）)]|\s+/u', '', $label);
        if (preg_match(self::OUTSIDE, $label) === 1) {
            return null;
        }
        if (preg_match('/^(?<who>.*?)(?<verb>'.self::APPROVE.')(?:人|人员)?的?(?:'.self::TAIL.')$/u', $label, $m) === 1) {
            return ['kind' => 'approve', 'verb' => $m['verb'], 'who' => $m['who']];
        }
        if (preg_match('/^(?<who>.*?)(?<verb>'.self::CHECK.')(?:人|人员|完成|现场)?的?(?:'.self::TAIL.')$/u', $label, $m) === 1) {
            return ['kind' => 'check', 'verb' => $m['verb'], 'who' => $m['who']];
        }
        // 「整改意见」「整改要求」「处理日期」多半是开单的人写的，不算
        if (preg_match('/^(?:实际)?(?<verb>'.self::FIX.')(?:(?:人|人员)(?:签字|签名)|完成?(?:结果|情况|情况说明|说明|日期|时间|照片)|(?:结果|情况|情况说明|说明)|后的?(?:照片|图片|情况))$/u', $label, $m) === 1) {
            return ['kind' => 'fix', 'verb' => $m['verb'], 'who' => ''];
        }
        // 「总经理意见」「财务主管签字」：只写了谁，没写动作
        if (preg_match('/^(?<who>.{2,8}?)(?:意见|批示|签字|签名)$/u', $label, $m) === 1 && (in_array($m['who'], ['上级', '领导'], true) || ApprovalWish::isRole($m['who']))) {
            return ['kind' => 'approve', 'verb' => '', 'who' => $m['who']];
        }

        return $label === '批示' || $label === '批语' ? ['kind' => 'approve', 'verb' => '', 'who' => ''] : null;
    }

    /**
     * 单子本身就是那件事的记录：「验收单」上的验收结论、「整改反馈」上的整改情况、「资质审查」上的审查结论，本来就是提单的人写。
     *
     * @param  array{kind: string, verb: string, who: string}  $duty
     */
    private static function isRecord(string $formName, array $duty): bool
    {
        return match ($duty['kind']) {
            // 「费用审批单」上的审批意见不是提单的人写的，只有审核、审查能是一件单独的事
            'approve' => in_array($duty['verb'], ['审核', '审查'], true) && str_contains($formName, $duty['verb']),
            'check' => preg_match('/'.self::same($duty['verb']).'/u', $formName) === 1,
            // 「整改通知单」「维修申请单」是先开单后做事
            default => preg_match('/'.self::CHECK.'/u', $formName) === 1 || self::isReport($formName, $duty),
        };
    }

    /** @param array{kind: string, verb: string, who: string} $duty */
    private static function isReport(string $formName, array $duty): bool
    {
        return preg_match('/'.self::same($duty['verb']).'.*(?:记录|报告|反馈|日志|台账)/u', $formName) === 1;
    }

    /**
     * 整改、验收这类：审批人本身就是做这件事的人（审批人取的是「验收人」「整改责任人」那一项）最准；其次看步骤名。
     *
     * @param  list<array>  $steps
     * @param  array{kind: string, verb: string, who: string}  $duty
     * @return list<string>
     */
    private static function doSteps(array $steps, array $duty, string $formName): array
    {
        $verb = '/'.self::same($duty['verb']).'/u';
        if ($duty['kind'] === 'fix' && self::isReport($formName, $duty)) {
            return [];
        }
        $byPerson = self::ids(array_filter($steps, static fn (array $s): bool => preg_match($verb, self::person($s)) === 1));
        if ($byPerson !== [] || self::isRecord($formName, $duty)) {
            return $byPerson;
        }

        // 「审核整改情况」是看别人整改得怎样，不是去整改
        return self::ids(array_filter($steps, static fn (array $s): bool => preg_match($verb, (string) ($s['name'] ?? '')) === 1
            && ($duty['kind'] === 'check' || preg_match('/'.self::APPROVE.'|'.self::CHECK.'/u', (string) $s['name']) !== 1)));
    }

    /**
     * 审批意见这类：写了谁的归谁；没写谁的归每条路上最后拍板的那一步，前面几步的话写在同意、拒绝时的意见里。
     *
     * @param  list<array>  $steps
     * @param  list<list<string>>  $paths
     * @param  array{kind: string, verb: string, who: string}  $duty
     * @return list<string>
     */
    private static function approveSteps(array $steps, array $paths, array $duty, string $formName): array
    {
        if ($duty['who'] !== '') {
            return self::ids(array_filter($steps, static fn (array $s): bool => self::sameRole($duty['who'], (string) ($s['name'] ?? '')) || self::sameRole($duty['who'], self::person($s))));
        }
        if (self::isRecord($formName, $duty)) {
            return [];
        }
        $named = $duty['verb'] === '' ? [] : self::ids(array_filter($steps, static fn (array $s): bool => str_contains((string) ($s['name'] ?? ''), $duty['verb'])));
        $last = [];
        foreach ($paths as $p) {
            $in = array_values(array_intersect($p, $named)) ?: $p;
            if ($in !== []) {
                $last[end($in)] = true;
            }
        }

        return array_map('strval', array_keys($last));
    }

    /** 「财务」对「财务主管审批」、「上级」对「直属上级审批」算同一个人；「经理」对「总经理」不算 */
    private static function sameRole(string $who, string $step): bool
    {
        $strip = static fn (string $s): string => (string) preg_replace('/(?:'.self::APPROVE.'|确认|签字|意见|人)+$/u', '', $s);
        $who = $strip($who);
        $step = $strip($step);

        return $who !== '' && $step !== '' && ($who === $step
            || (mb_strlen($who) >= 2 && str_starts_with($step, $who))
            || (in_array($who, ['上级', '领导'], true) && str_ends_with($step, $who)));
    }

    /** 同一条路上有两步都要填同一项：分不清 @param list<list<string>> $paths @param list<string> $ids */
    private static function clash(array $paths, array $ids): bool
    {
        foreach ($paths as $p) {
            if (count(array_intersect($p, $ids)) > 1) {
                return true;
            }
        }

        return false;
    }

    private static function same(string $verb): string
    {
        return '(?:'.(self::SAME[$verb] ?? $verb).')';
    }

    /** 审批人取的是单子上哪一项（「验收人」「整改责任人」） */
    private static function person(array $step): string
    {
        return ($step['approver']['mode'] ?? '') === 'memberField' ? (string) ($step['approver']['memberFieldLabel'] ?? '') : '';
    }

    /** @param array<int, array> $steps @return list<string> */
    private static function ids(array $steps): array
    {
        return array_values(array_map(static fn (array $s): string => (string) ($s['id'] ?? ''), $steps));
    }

    /**
     * 绝不能放开的项：当审批人用的、审批条件用到的、公式要拿去算的、选数据自动带过来的。
     *
     * @param  array<int, array>  $fields
     * @param  array<int, array>  $nodes
     * @param  array<string, string>  $approvers
     * @return array<string, true>
     */
    private static function locked(array $fields, array $nodes, array $approvers): array
    {
        $out = array_fill_keys(array_map('strval', array_keys($approvers)), true);
        foreach (ApprovalWish::rules($nodes) as $r) {
            $out[(string) ($r['fieldId'] ?? '')] = true;
        }
        $formulas = '';
        foreach ($fields as $f) {
            $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
            $formulas .= "\n".(string) ($s['defaultFormulaText'] ?? '')."\n".(string) ($s['formulaText'] ?? '');
            foreach ((array) ($s['mappingRules'] ?? []) as $r) {
                if (is_array($r)) {
                    $out[(string) ($r['targetFieldId'] ?? '')] = true;
                }
            }
        }
        foreach ($fields as $f) {
            foreach (['label', 'id', 'code'] as $k) {
                if ((string) ($f[$k] ?? '') !== '' && str_contains($formulas, '['.$f[$k].']')) {
                    $out[(string) ($f['id'] ?? '')] = true;
                }
            }
        }

        return $out;
    }

    /**
     * 交给审批人填的，提单时不能再必填，不然员工得替审批人编一个。
     *
     * @param  array<int, mixed>  $fields
     * @param  array<string, true>  $ids
     * @return array{0: array<int, mixed>, 1: list<string>}
     */
    private static function optional(array $fields, array $ids): array
    {
        $labels = [];
        foreach ($fields as $n => $f) {
            if (is_array($f) && ($f['required'] ?? false) === true && isset($ids[(string) ($f['id'] ?? '')])) {
                $fields[$n]['required'] = false;
                $labels[] = '「'.($f['label'] ?? '').'」';
            }
        }

        return [$fields, $labels];
    }

    // ---------- 步骤 ----------

    /** 普通审批步骤。告知确认、下发办理有自己的规矩，不碰 */
    public static function plain(array $node): bool
    {
        return ($node['type'] ?? '') === 'approval' && in_array((string) ($node['kind'] ?? 'approve'), ['', 'approve'], true);
    }

    /** 还没补过：按钮里没有「退回」这一项 */
    private static function fresh(array $node): bool
    {
        return self::plain($node) && ! in_array('rollback', array_column((array) ($node['buttons'] ?? []), 'key'), true);
    }

    /** 找不到人时会被悄悄跳过（没写也按跳过算，和引擎一致）。提交人自己审的那种不会找不到人 */
    public static function skips(array $node): bool
    {
        return self::plain($node) && ($node['approver']['mode'] ?? '') !== 'initiator' && in_array($node['advanced']['emptyPolicy'] ?? '', ['', 'skip'], true);
    }

    public static function canRollback(array $node): bool
    {
        foreach ((array) ($node['buttons'] ?? []) as $b) {
            if (is_array($b) && ($b['key'] ?? '') === 'rollback') {
                return ($b['enabled'] ?? true) === true;
            }
        }

        return false;
    }

    /** @return list<string> 这一步能填的项 */
    public static function editable(array $node): array
    {
        return array_values(array_map(static fn (array $p): string => (string) ($p['fieldId'] ?? ''),
            array_filter((array) ($node['fields'] ?? []), static fn ($p): bool => is_array($p) && ($p['visibility'] ?? '') === 'editable')));
    }

    public static function pause(array $node): array
    {
        if (self::skips($node)) {
            $node['advanced'] = array_replace(['autoApprove' => [], 'emptyPolicyMembers' => []], is_array($node['advanced'] ?? null) ? $node['advanced'] : [], ['emptyPolicy' => 'pause']);
        }

        return $node;
    }

    /**
     * 开退回。候选是「发起人 + 前面批过的人」，界面默认选发起人；退给发起人、改完重新提交后从头审，
     * 不用「直接回到当前这一步」：那样不会重新判断金额分档，改大金额就能绕过更高一级。
     */
    public static function rollback(array $node): array
    {
        if (! self::plain($node) || self::canRollback($node)) {
            return $node;
        }
        $buttons = array_values(array_filter((array) ($node['buttons'] ?? []), static fn ($b): bool => is_array($b) && ($b['key'] ?? '') !== 'rollback'));
        // 没配按钮的步骤引擎默认能同意、拒绝；只写一个退回，界面上就没有同意了
        if ($buttons === []) {
            $buttons = [
                ['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true],
                ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => true],
            ];
        }
        $node['buttons'] = [...$buttons, ['key' => 'rollback', 'name' => '退回', 'label' => '退回', 'enabled' => true, 'scope' => 'all_before', 'resumeMode' => 'restart', 'commentRequired' => true]];

        return $node;
    }

    /** @param list<array{id: string, label: string}> $give */
    public static function allow(array $node, array $give): array
    {
        $perms = [];
        foreach ((array) ($node['fields'] ?? []) as $p) {
            if (is_array($p)) {
                $perms[(string) ($p['fieldId'] ?? '')] = $p;
            }
        }
        foreach ($give as $f) {
            $perms[$f['id']] = ['fieldId' => $f['id'], 'label' => $f['label'], 'visibility' => 'editable'];
        }
        $node['fields'] = array_values($perms);

        return $node;
    }

    /** 每个审批步骤过一遍，分支里的也算 @param array<int, mixed> $nodes @return array<int, mixed> */
    public static function walk(array $nodes, callable $change): array
    {
        foreach ($nodes as $i => $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['type'] ?? '') === 'approval') {
                $nodes[$i] = $change($node);
            }
            foreach ((array) ($node['branches'] ?? []) as $b => $branch) {
                if (is_array($branch) && is_array($branch['children'] ?? null)) {
                    $nodes[$i]['branches'][$b]['children'] = self::walk($branch['children'], $change);
                }
            }
        }

        return $nodes;
    }

    /**
     * 单子可能走的每一条路（只列普通审批步骤）。
     *
     * @param  array<int, mixed>  $nodes
     * @return list<list<string>>
     */
    private static function paths(array $nodes): array
    {
        $paths = [[]];
        foreach ($nodes as $node) {
            $next = [];
            if (is_array($node) && self::plain($node)) {
                $next = [[(string) ($node['id'] ?? '')]];
            } elseif (is_array($node) && ($node['type'] ?? '') === 'condition') {
                foreach ((array) ($node['branches'] ?? []) as $b) {
                    array_push($next, ...self::paths((array) ($b['children'] ?? [])));
                }
            }
            if ($next === []) {
                continue;
            }
            $joined = [];
            foreach ($paths as $a) {
                foreach ($next as $b) {
                    $joined[] = [...$a, ...$b];
                }
            }
            // 条件一个接一个时路数会相乘，封顶
            $paths = array_slice($joined, 0, 500);
        }

        return $paths;
    }

    /** @param list<string> $items */
    private static function listed(array $items, string $glue): string
    {
        $n = count($items);

        return implode($glue, array_slice($items, 0, self::LIST)).($n > self::LIST ? " 等 {$n} 处" : '');
    }

    /** @return array{level: string, code: string, message: string, path: string, hint: null} */
    private static function note(string $code, string $message, string $level = ValidationIssue::INFO): array
    {
        return ['level' => $level, 'code' => $code, 'message' => $message, 'path' => 'approval_flows', 'hint' => null];
    }
}
