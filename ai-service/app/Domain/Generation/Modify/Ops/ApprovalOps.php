<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * 审批流上以前对话里落不了的三样（W3 · 审批流聪明化）：
 *  - add_condition_branch：「超过一万要老板批」→ 按某一项分支，满足条件的多走一步（其它情况照常往下走）；
 *  - set_node_cc：「批完抄送给财务 / 抄送发起人的上级」→ 某一步的抄送人；
 *  - set_node_signature：「审批时要手写签字」→ 某一步开启手写签名（签名留在审批记录里）。
 *
 * 图的形状照 vueweb approval-flow-designer/types.ts：条件节点里每条分支一条子链，必须有且只有一条兜底分支；
 * 抄送挂在审核节点的 cc 上，不是单独的节点；审批人、抄送人只能是主管 / 单据上的人员项 / 发起人（平台没实现角色）。
 */
final class ApprovalOps
{
    // 复测 F24（HK24 · G-1）：set_branch_condition 只由程序生成（改分档时改原分支的门槛，不再叠新分支），不写进给模型的说明
    public const OPS = ['add_condition_branch', 'set_node_cc', 'set_node_signature', 'set_branch_condition'];

    public const SPEC = <<<'SPEC'
    // ---- 审批聪明化（W3）----
    // 「超过一万要老板批」「重大隐患要分管副总批」：按单据上的一项分支，满足时多走 steps 里的几步，其它情况照常往下走。
    //   放在哪一步后面写 afterNodeId（不写放最后）；operator 取 gt / gte / lt / lte / eq / ne；数字项比大小，选项项用 eq 比某个选项
    //   老板 = 发起人的第 2 / 3 级主管（deptLeader + deptLeaderLevel），或单据上专门的人员项（memberField）
    { "op": "add_condition_branch", "formKey": "frm_x", "afterNodeId": "appr_2", "fieldId": "fld_6", "operator": "gt", "value": "10000",
      "name": "金额超过一万", "steps": [ { "name": "总经理审批", "approver": { "mode": "deptLeader", "deptLeaderLevel": 3 } } ] },
    // 「批完抄送给财务」：cc 和审批人一样只能是主管 / 单据上的人员项 / 发起人；要抄送某个固定的人，先在单据上加一个人员项
    { "op": "set_node_cc", "formKey": "frm_x", "nodeId": "appr_3", "cc": { "mode": "memberField", "memberFieldCode": "finance_officer" } },
    // 「审批时要手写签字」：这一步开启手写签名（required=true 不签不能提交）；签名留在审批记录里，不会进打印模板
    { "op": "set_node_signature", "formKey": "frm_x", "nodeId": "appr_2", "enabled": true, "required": true },
    // 会签 / 或签：update_node_approver 的 strategy，all = 都同意才过（会签），any = 一人同意就过（或签）
    // 「三级审批」= 三步依次审批；「财务和法务都同意」= 两步（或单据上一个多选人员项 + strategy all）
SPEC;

    private const OPERATORS = ['gt', 'gte', 'lt', 'lte', 'eq', 'ne', 'in', 'notIn', 'contains', 'notEmpty', 'empty'];

    public static function apply(BlueprintPatcher $p, Blueprint $blueprint, string $name, array $op): Blueprint
    {
        return match ($name) {
            'add_condition_branch' => self::addBranch($p, $blueprint, $op),
            'set_node_cc' => self::setCc($p, $blueprint, $op),
            'set_node_signature' => self::setSignature($p, $blueprint, $op),
            'set_branch_condition' => self::setBranchCondition($p, $blueprint, $op),
        };
    }

    /**
     * 复测 F24（HK24 · G-1）：「分档线从三千改成五千」——改原来那条分支的比较和金额（条件节点、分支的名字跟着改），不叠新分支。
     * { "op": "set_branch_condition", "formKey": "frm_x", "branchId": "br_6", "operator": "lt", "value": "5000" }
     */
    private static function setBranchCondition(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow, $blueprint] = $p->opsRequireFlow($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $branchId = trim((string) ($op['branchId'] ?? ''));
        $operator = (string) ($op['operator'] ?? '');
        if (! in_array($operator, ['gt', 'gte', 'lt', 'lte'], true)) {
            throw PatchRejectedException::of("条件运算 {$operator} 不认识。", 'operator 只能是 gt / gte / lt / lte。');
        }
        $value = self::number(trim((string) ($op['value'] ?? '')));
        if ($value === null) {
            throw PatchRejectedException::of('分档的金额要写成数，比如 5000。');
        }
        $label = '';
        $old = '';
        $walk = static function (array $nodes) use (&$walk, $branchId, $operator, $value, &$label, &$old): array {
            foreach ($nodes as $i => $node) {
                foreach (is_array($node['branches'] ?? null) ? $node['branches'] : [] as $j => $branch) {
                    if ((string) ($branch['id'] ?? '') === $branchId && ! empty($branch['condition']['rules']) && count($branch['condition']['rules']) === 1) {
                        $rule = $branch['condition']['rules'][0];
                        $old = (string) ($rule['fieldLabel'] ?? '').self::operatorText((string) ($rule['operator'] ?? '')).(string) ($rule['value'] ?? '');
                        $nodes[$i]['branches'][$j]['condition']['rules'][0]['operator'] = $operator;
                        $nodes[$i]['branches'][$j]['condition']['rules'][0]['value'] = $value;
                        $label = mb_substr(trim((string) ($rule['fieldLabel'] ?? '')).trim(self::operatorText($operator)).$value, 0, 30);
                        $nodes[$i]['branches'][$j]['name'] = $label;
                        if (count(array_filter((array) $node['branches'], static fn ($b): bool => is_array($b) && empty($b['isDefault']))) === 1) {
                            $nodes[$i]['name'] = $label;
                        }

                        return $nodes;
                    }
                    $nodes[$i]['branches'][$j]['children'] = $walk(is_array($branch['children'] ?? null) ? $branch['children'] : []);
                }
            }

            return $nodes;
        };
        $nodes = $walk(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []);
        if ($label === '') {
            throw PatchRejectedException::of("表单「{$formName}」的审批里没有分支 {$branchId}（或它不是只按一项判断的分支）。");
        }
        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $nodes;
        $flows[$at]['__frozen'] = true;
        $p->opsFlowPatched($formKey);
        $p->opsNote('info', 'modify.branch_changed', "表单「{$formName}」的审批分档：「{$old}」改成「{$label}」。");

        return $blueprint->with('approval_flows', $flows);
    }

    // ---------- 条件分支 ----------

    private static function addBranch(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow, $blueprint] = $p->opsRequireFlow($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $fields = $blueprint->fields($formKey);
        $fAt = FormOps::find(array_values($fields), (string) ($op['fieldId'] ?? ''));
        $fields = array_values($fields);

        if ($fAt === null) {
            throw PatchRejectedException::of(
                "表单「{$formName}」里没有 ".($op['fieldId'] ?? '').' 这一项，分支没法按它判断。',
                'fieldId 用这张单据上的项（金额、等级这类）：'.BlueprintPatcher::opsFieldList($fields, ['number', 'select', 'radio', 'checkbox', 'multi_select', 'department_picker', 'member_picker', 'input_text']).'；单据上没有就同一批里先 add_field。',
            );
        }

        $field = $fields[$fAt];
        $operator = (string) ($op['operator'] ?? 'gte');

        if (! in_array($operator, self::OPERATORS, true)) {
            throw PatchRejectedException::of("条件运算 {$operator} 不认识。", 'operator 只能是 '.implode(' / ', self::OPERATORS).'。');
        }

        $value = is_array($op['value'] ?? null) ? implode(',', array_map('strval', $op['value'])) : trim((string) ($op['value'] ?? ''));

        if (($field['type'] ?? '') === 'number' && in_array($operator, ['gt', 'gte', 'lt', 'lte', 'eq', 'ne'], true)) {
            $value = self::number($value);

            if ($value === null) {
                throw PatchRejectedException::of('「'.$field['label'].'」是数字，条件的值要写成数，比如 10000（一万）。');
            }
        }

        if (in_array($field['type'] ?? '', ['select', 'radio', 'checkbox', 'multi_select'], true) && $value !== '') {
            $options = array_map(static fn ($o): string => (string) (is_array($o) ? ($o['label'] ?? '') : $o), (array) ($field['specialSettings']['options'] ?? []));

            foreach (explode(',', $value) as $v) {
                if (! in_array(trim($v), $options, true)) {
                    throw PatchRejectedException::of(
                        '「'.$field['label'].'」没有「'.trim($v).'」这个选项。',
                        'value 用它现有的选项：'.implode('、', $options).'。',
                    );
                }
            }
        }

        if ($value === '' && ! in_array($operator, ['empty', 'notEmpty'], true)) {
            throw PatchRejectedException::of('分支条件没给值。', '写 value，比如金额写 10000。');
        }

        $steps = array_values(array_filter(is_array($op['steps'] ?? null) ? $op['steps'] : [], 'is_array'));

        if ($steps === [] && is_array($op['approver'] ?? null)) {
            $steps = [['name' => (string) ($op['stepName'] ?? '审批'), 'approver' => $op['approver']]];
        }

        if ($steps === []) {
            throw PatchRejectedException::of('满足条件时要多走哪一步没说。', 'steps 写 [{ "name": "总经理审批", "approver": { "mode": "deptLeader", "deptLeaderLevel": 3 } }]。');
        }

        $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
        $seq = self::maxSeq($nodes);
        $children = [];

        foreach ($steps as $step) {
            $children[] = self::approvalNode($p, 'appr_'.(++$seq), trim((string) ($step['name'] ?? '')) ?: '审批', is_array($step['approver'] ?? null) ? $step['approver'] : [], $fields);
        }

        $label = trim((string) ($op['name'] ?? '')) ?: $field['label'].self::operatorText($operator).$value;
        $cond = [
            'id' => 'cond_'.(++$seq),
            'type' => 'condition',
            'name' => mb_substr($label, 0, 30),
            'branches' => [
                [
                    'id' => 'br_'.(++$seq),
                    'name' => mb_substr($label, 0, 30),
                    'priority' => 1,
                    'isDefault' => false,
                    'condition' => ['logic' => 'all', 'rules' => [[
                        'id' => 'rule_'.(++$seq),
                        'fieldId' => (string) $field['id'],
                        'fieldLabel' => (string) $field['label'],
                        'fieldType' => (string) $field['type'],
                        'isSubfield' => ($field['parentId'] ?? null) !== null,
                        'operator' => $operator,
                        'value' => $value,
                        'value2' => '',
                    ]]],
                    'children' => $children,
                ],
                [
                    // 兜底分支必须有且只有一条，否则条件都不中时运行时直接报错
                    'id' => 'br_'.(++$seq),
                    'name' => trim((string) ($op['elseName'] ?? '')) ?: '其它情况',
                    'priority' => 2,
                    'isDefault' => true,
                    'condition' => ['logic' => 'all', 'rules' => []],
                    'children' => [],
                ],
            ],
        ];

        $after = trim((string) ($op['afterNodeId'] ?? ''));
        $out = [];
        $placed = false;

        if (($op['position'] ?? '') === 'first') {
            $out[] = $cond;
            $placed = true;
        }

        foreach ($nodes as $node) {
            $out[] = $node;

            if (! $placed && $after !== '' && (string) ($node['id'] ?? '') === $after) {
                $out[] = $cond;
                $placed = true;
            }
        }

        if (! $placed && $after !== '') {
            throw PatchRejectedException::of(
                '审批流里没有顶层步骤 '.$after.'，分支不知道放哪。',
                '用节点清单里的 id 写 afterNodeId，不写就放在最后。',
            );
        }

        if (! $placed) {
            $out[] = $cond;
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $out;
        $flows[$at]['__frozen'] = true;
        $p->opsFlowPatched($formKey);
        $p->opsNote('info', 'modify.branch_added', "表单「{$formName}」的审批加了条件：「{$field['label']}」".self::operatorText($operator).$value.' 时多走「'
            .implode('」→「', array_map(static fn (array $n): string => $n['name'].'（'.ChangeDiff::who($n).'）', $children)).'」，其它情况照常往下走。');

        return $blueprint->with('approval_flows', $flows);
    }

    // ---------- 抄送 ----------

    private static function setCc(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow, $blueprint] = $p->opsRequireFlow($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $cc = is_array($op['cc'] ?? null) ? $op['cc'] : [];
        $mode = (string) ($cc['mode'] ?? '');

        if (! in_array($mode, ['memberField', 'deptLeader', 'initiator', 'member'], true)) {
            throw PatchRejectedException::of(
                '抄送人只能是主管、单据上的人员项或发起人。',
                'cc.mode 取 deptLeader（带 deptLeaderLevel）/ memberField（带 memberFieldCode）/ initiator；要抄送某个固定的人，先 add_field 一个人员项再按它抄送。',
            );
        }

        // 和审批人一套来源，校验也用同一份（找不到人员项会把现有的列出来）
        $config = $p->opsApprover($cc + ['strategy' => 'all'], $blueprint->fields($formKey));
        unset($config['strategy']);

        $nodeId = (string) ($op['nodeId'] ?? '');
        $label = null;
        $nodes = self::mapNode($flow['flow']['nodes'] ?? [], $nodeId, static function (array $node) use ($config, &$label): array {
            if (($node['type'] ?? '') !== 'approval') {
                return $node;
            }
            $node['cc'] = $config;
            $label = (string) ($node['name'] ?? '');

            return $node;
        });

        if ($label === null) {
            throw PatchRejectedException::of("审批流里没有审核步骤 {$nodeId}。", '用节点清单里审核步骤（appr_）的 id。');
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $nodes;
        $flows[$at]['__frozen'] = true;
        $p->opsFlowPatched($formKey);
        $p->opsNote('info', 'modify.cc_set', "表单「{$formName}」审批到「{$label}」时抄送给".ChangeDiff::who(['approver' => $config]).'（对方在「抄送我的」里能看，不能批）。');

        return $blueprint->with('approval_flows', $flows);
    }

    // ---------- 手写签名 ----------

    private static function setSignature(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow, $blueprint] = $p->opsRequireFlow($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $enabled = (bool) ($op['enabled'] ?? true);
        $required = $enabled && (bool) ($op['required'] ?? true);
        $nodeId = (string) ($op['nodeId'] ?? '');
        $all = $nodeId === '' || $nodeId === '*';
        $labels = [];

        $walk = static function (array $nodes) use (&$walk, $all, $nodeId, $enabled, $required, &$labels): array {
            foreach ($nodes as $i => $node) {
                if (($node['type'] ?? '') === 'approval' && ($all || (string) ($node['id'] ?? '') === $nodeId)) {
                    $nodes[$i]['signature'] = ['enabled' => $enabled, 'required' => $required];
                    $labels[] = (string) ($node['name'] ?? '');
                }

                foreach (is_array($node['branches'] ?? null) ? $node['branches'] : [] as $j => $branch) {
                    $nodes[$i]['branches'][$j]['children'] = $walk(is_array($branch['children'] ?? null) ? $branch['children'] : []);
                }
            }

            return $nodes;
        };
        $nodes = $walk(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []);

        if ($labels === []) {
            throw PatchRejectedException::of("审批流里没有审核步骤 {$nodeId}。", '用节点清单里审核步骤（appr_）的 id；每一步都要签就不写 nodeId。');
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $nodes;
        $flows[$at]['__frozen'] = true;
        $p->opsFlowPatched($formKey);
        $p->opsNote('info', 'modify.signature_set', "表单「{$formName}」审批的「".implode('」「', $labels).'」'
            .($enabled ? '要手写签名'.($required ? '（不签不能提交）' : '').'，签名留在审批记录里' : '不再要手写签名').'。');

        return $blueprint->with('approval_flows', $flows);
    }

    // ---------- 小工具 ----------

    private static function approvalNode(BlueprintPatcher $p, string $id, string $name, array $approver, array $fields): array
    {
        $built = $p->opsApprover($approver, $fields);

        return [
            'id' => $id,
            'type' => 'approval',
            'name' => mb_substr($name, 0, 30),
            'approver' => $built,
            'cc' => $p->opsSourceConfig('member'),
            'fields' => [],
            'buttons' => [
                ['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true],
                ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => true],
                ['key' => 'transfer', 'name' => '转交', 'label' => '转交', 'enabled' => true],
            ],
            // 复测 F23（HK23 · G-9）：按单上人员项 / 指定成员 / 角色审的，找不到人时流程暂停（不自动跳过）
            // 缺口 1（G1）：按人员项 / 指定成员 / 角色审的不「发起人本人自动同意」
            'advanced' => ['autoApprove' => \App\Domain\Generation\Followthrough\ApproverFields::autoApproveFor((string) ($built['mode'] ?? '')), 'emptyPolicy' => \App\Domain\Generation\Followthrough\ApproverFields::emptyPolicyFor((string) ($built['mode'] ?? '')), 'emptyPolicyMembers' => []],
            'signature' => ['enabled' => false, 'required' => false],
        ];
    }

    /** 整棵树里（含分支）编号的最大序号，新节点接着往后编，不和分支里的撞 */
    private static function maxSeq(array $nodes): int
    {
        $max = 0;

        foreach ($nodes as $node) {
            if (preg_match('/_(\d+)$/', (string) ($node['id'] ?? ''), $m) === 1) {
                $max = max($max, (int) $m[1]);
            }

            foreach (is_array($node['branches'] ?? null) ? $node['branches'] : [] as $branch) {
                if (preg_match('/_(\d+)$/', (string) ($branch['id'] ?? ''), $m) === 1) {
                    $max = max($max, (int) $m[1]);
                }

                foreach ((array) ($branch['condition']['rules'] ?? []) as $rule) {
                    if (is_array($rule) && preg_match('/_(\d+)$/', (string) ($rule['id'] ?? ''), $m) === 1) {
                        $max = max($max, (int) $m[1]);
                    }
                }

                $max = max($max, self::maxSeq(is_array($branch['children'] ?? null) ? $branch['children'] : []));
            }
        }

        return $max;
    }

    private static function mapNode(array $nodes, string $nodeId, callable $mutate): array
    {
        foreach ($nodes as $i => $node) {
            if ((string) ($node['id'] ?? '') === $nodeId) {
                $nodes[$i] = $mutate($node);

                continue;
            }

            foreach (is_array($node['branches'] ?? null) ? $node['branches'] : [] as $j => $branch) {
                $nodes[$i]['branches'][$j]['children'] = self::mapNode(is_array($branch['children'] ?? null) ? $branch['children'] : [], $nodeId, $mutate);
            }
        }

        return $nodes;
    }

    /** 「一万」「1万」「10,000」「5千」都认成数 */
    private static function number(string $raw): ?string
    {
        $raw = str_replace([',', '，', ' ', '元'], '', $raw);

        if (preg_match('/^(\d+(?:\.\d+)?)(万|千|w|k)?$/iu', $raw, $m) === 1) {
            $n = (float) $m[1] * match (mb_strtolower($m[2] ?? '')) { '万', 'w' => 10000, '千', 'k' => 1000, default => 1 };

            return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        }

        $cn = ['一' => 1, '两' => 2, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9, '十' => 10];

        if (preg_match('/^([一两二三四五六七八九十])(万|千)$/u', $raw, $m) === 1) {
            return (string) ($cn[$m[1]] * ($m[2] === '万' ? 10000 : 1000));
        }

        return null;
    }

    private static function operatorText(string $operator): string
    {
        return ['gt' => ' 超过 ', 'gte' => ' 达到 ', 'lt' => ' 低于 ', 'lte' => ' 不超过 ', 'eq' => ' 是 ', 'ne' => ' 不是 ', 'in' => ' 是其中之一：', 'notIn' => ' 不是：', 'contains' => ' 包含 ', 'notEmpty' => ' 填了', 'empty' => ' 没填'][$operator] ?? ' ';
    }
}
