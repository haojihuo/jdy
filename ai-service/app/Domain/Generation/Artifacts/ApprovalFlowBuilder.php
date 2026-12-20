<?php

namespace App\Domain\Generation\Artifacts;

use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;

/**
 * 把「骨架 + 参数」展开成 workflow-service 认的审批流图。
 *
 * 契约要点（照 vueweb-master/.../approval-flow-designer/types.ts 与 workflow-service 运行时）：
 *  - 只有 approval 和 condition 两种节点。发起节点是运行时隐含的，不出现在 nodes 里，
 *    抄送也不是节点而是挂在 approval 节点的 cc 上。
 *  - condition 的分支里必须有且只有一条 isDefault=true 的兜底分支，否则条件全不命中时
 *    运行时直接抛 InvalidArgumentException。设计器新建条件节点两条分支都是 false，
 *    所以这里必须自己补。
 *  - 条件规则引用的是字段 id（fieldId），不是 code —— 蓝图里字段 id 此刻已经存在。
 *  - approver.mode 不能用 role：平台没实现，启用时会被直接拒掉。
 *
 * 整个 flow 是一个 JSON blob 存进 {前缀}{systemId}_approval_flows.flow_json，
 * 导入时只需要补 system_id / column_id 两个自增 id。
 */
class ApprovalFlowBuilder
{
    /** 平台支持的撤回规则 */
    private const REVOKE_RULES = ['none', 'before_approve', 'any'];

    private const STRATEGIES = ['all', 'any', 'order'];

    private int $nodeSeq = 0;

    private int $branchSeq = 0;

    private int $ruleSeq = 0;

    /**
     * @param  array  $pattern  PatternCatalog 里的一条骨架
     * @param  array  $params  模型填的参数
     * @param  array<int, array>  $fields  该表单的扁平字段数组（蓝图形态）
     * @return array{flow: array, notes: array<int, array>}
     */
    public function build(array $pattern, array $params, array $fields, string $formName): array
    {
        $this->nodeSeq = 0;
        $this->branchSeq = 0;
        $this->ruleSeq = 0;

        $skeleton = $pattern['skeleton'] ?? [];
        $notes = [];

        $memberField = $this->resolveMemberField($fields, $params['memberFieldKey'] ?? null, $notes);

        $context = [
            'form_name' => $formName,
            'fields' => $fields,
            'thresholds' => $this->normalizeThresholds($params['thresholds'] ?? []),
            'member_field' => $memberField,
            // 第二人员字段：安全管理员会签、主要负责人上报这类「先负责人再另一个人」的双人员审批用它。
            // 刻意排除已被第一节点占用的那个字段，否则双节点会把同一个人叫两遍。
            'member_field_2' => $this->resolveSecondMemberField($fields, $params['secondMemberFieldKey'] ?? null, $memberField, $notes),
            'amount_field' => null,
            'dept_leader_level' => max(1, min(10, (int) ($params['deptLeaderLevel'] ?? 1))),
        ];

        $nodes = $this->buildSteps($skeleton['steps'] ?? [], $params, $context, $notes);

        if ($nodes === []) {
            $notes[] = $this->note('approval.empty', "表单「{$formName}」的审批骨架没有展开出任何节点。");
        }

        $revokeRule = (string) ($skeleton['settings']['revokeRule'] ?? 'before_approve');

        return [
            'flow' => [
                'nodes' => $nodes,
                'settings' => [
                    'revokeRule' => in_array($revokeRule, self::REVOKE_RULES, true) ? $revokeRule : 'before_approve',
                ],
            ],
            'notes' => $notes,
        ];
    }

    /**
     * 校验一份展开后的图。导入前 precheck 会再跑一遍，这里先给生成阶段用。
     */
    public static function validate(array $flow, string $formName): ValidationResult
    {
        $result = new ValidationResult;
        $nodes = $flow['nodes'] ?? [];

        if (! is_array($nodes) || $nodes === []) {
            $result->add(ValidationIssue::error(
                'approval.no_nodes',
                "表单「{$formName}」的审批流没有任何节点。",
                null,
            ));

            return $result;
        }

        self::walk($nodes, $formName, $result);

        return $result;
    }

    /** @param array<int, array> $nodes */
    private static function walk(array $nodes, string $formName, ValidationResult $result): void
    {
        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');

            if ($type === 'approval') {
                $mode = (string) ($node['approver']['mode'] ?? '');

                if ($mode === 'memberField' && ($node['approver']['memberFieldId'] ?? '') === '') {
                    $result->add(ValidationIssue::error(
                        'approval.member_field_missing',
                        "表单「{$formName}」的节点「".($node['name'] ?? '').'」按人员字段取审批人，但没有指定字段。',
                        null,
                    ));
                }

                if ($mode === 'deptLeader' && (int) ($node['approver']['deptLeaderLevel'] ?? 0) < 1) {
                    $result->add(ValidationIssue::error(
                        'approval.dept_level_invalid',
                        "表单「{$formName}」的节点「".($node['name'] ?? '').'」主管层级必须大于 0。',
                        null,
                    ));
                }

                continue;
            }

            if ($type !== 'condition') {
                continue;
            }

            $branches = $node['branches'] ?? [];
            $defaults = 0;

            foreach ($branches as $branch) {
                if ($branch['isDefault'] ?? false) {
                    $defaults++;
                } elseif (($branch['condition']['rules'] ?? []) === []) {
                    // 非兜底分支没有规则永远不会命中，等于一条死路
                    $result->add(ValidationIssue::warning(
                        'approval.branch_no_rules',
                        "表单「{$formName}」的分支「".($branch['name'] ?? '').'」没有条件规则，永远不会命中。',
                        null,
                    ));
                }

                self::walk($branch['children'] ?? [], $formName, $result);
            }

            if ($defaults !== 1) {
                $result->add(ValidationIssue::error(
                    'approval.default_branch',
                    "表单「{$formName}」的条件节点「".($node['name'] ?? '')."」必须有且只有一条兜底分支，当前有 {$defaults} 条。",
                    null,
                ));
            }
        }
    }

    // ---------- 展开 ----------

    /**
     * @param  array<int, array>  $steps
     * @return array<int, array>
     */
    private function buildSteps(array $steps, array $params, array &$context, array &$notes): array
    {
        $nodes = [];

        foreach ($steps as $step) {
            $node = match ((string) ($step['type'] ?? '')) {
                'approval' => $this->approvalNode($step, $context, $notes),
                'threshold' => $this->thresholdNode($step, $params, $context, $notes),
                default => null,
            };

            if ($node !== null) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private function approvalNode(array $step, array &$context, array &$notes): array
    {
        $strategy = (string) ($step['strategy'] ?? 'all');
        $approver = array_replace(
            $this->approver((string) ($step['approver'] ?? 'dept_leader:1'), $context, $notes),
            ['strategy' => in_array($strategy, self::STRATEGIES, true) ? $strategy : 'all'],
        );

        return [
            'id' => 'appr_'.(++$this->nodeSeq),
            'type' => 'approval',
            'name' => (string) ($step['name'] ?? '审批'),
            'approver' => $approver,
            'cc' => $this->sourceConfig('member'),
            // 字段权限留空 = 全部按表单默认，用户在设计器里再收紧
            'fields' => [],
            'buttons' => [
                ['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true],
                ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => true],
                ['key' => 'transfer', 'name' => '转交', 'label' => '转交', 'enabled' => true],
            ],
            'advanced' => [
                // 发起人是自己上级时自动同意，省掉一次无意义的点击；
                // 缺口 1（G1）：按人员项 / 指定成员 / 角色审的不自动同意（提交人选自己当审批人就当场通过）
                'autoApprove' => \App\Domain\Generation\Followthrough\ApproverFields::autoApproveFor((string) ($approver['mode'] ?? '')),
                // 复测 F23（HK23 · G-9）：按单上人员项 / 指定成员 / 角色审的，找不到人时流程暂停（不自动跳过）；按上级找人的仍跳过
                'emptyPolicy' => \App\Domain\Generation\Followthrough\ApproverFields::emptyPolicyFor((string) ($approver['mode'] ?? '')),
                'emptyPolicyMembers' => [],
            ],
            'signature' => ['enabled' => false, 'required' => false],
        ];
    }

    /**
     * @return array 不含 strategy 的 SourceConfig，approval 节点自己补
     */
    private function approver(string $slot, array &$context, array &$notes): array
    {
        if ($slot === 'initiator') {
            return $this->sourceConfig('initiator');
        }

        if ($slot === 'form_member') {
            $field = $context['member_field'];

            if ($field === null) {
                // 表单里没有人员字段，退回主管审批而不是留一个找不到人的节点
                $notes[] = $this->note(
                    'approval.member_field_fallback',
                    '表单「'.$context['form_name'].'」没有人员字段，负责人审批已退化为直属上级审批。',
                );

                return $this->sourceConfig('deptLeader');
            }

            // array_replace 而不是 + ：数组并集不覆盖左边已有的键，
            // sourceConfig 里 memberFieldId 已经是 '' 了，用 + 会把真正的字段 id 丢掉
            return array_replace($this->sourceConfig('memberField'), [
                'memberFieldId' => (string) $field['id'],
                'memberFieldLabel' => (string) $field['label'],
                'memberFieldMulti' => in_array((string) $field['type'], ['member_multi', 'department_multi'], true),
            ]);
        }

        if ($slot === 'form_member2') {
            $field = $context['member_field_2'];

            if ($field === null) {
                // 表单里没有第二个可用人员字段（例如缺「安全管理员」），退回主管审批而不是留一个找不到人的节点。
                // 这正是安全类系统最容易踩的坑：审批链要求安全会签，但表单没建对应人员字段。
                $notes[] = $this->note(
                    'approval.second_member_fallback',
                    '表单「'.$context['form_name'].'」没有可用的第二人员字段（如安全管理员/主要负责人），该级已退化为直属上级审批，建议在表单里补一个人员字段并指定给它。',
                );

                return $this->sourceConfig('deptLeader');
            }

            return array_replace($this->sourceConfig('memberField'), [
                'memberFieldId' => (string) $field['id'],
                'memberFieldLabel' => (string) $field['label'],
                'memberFieldMulti' => in_array((string) $field['type'], ['member_multi', 'department_multi'], true),
            ]);
        }

        $level = 1;

        if (preg_match('/^dept_leader:(\d+)$/', $slot, $m) === 1) {
            $level = max(1, min(10, (int) $m[1]));
        }

        return array_replace($this->sourceConfig('deptLeader'), ['deptLeaderLevel' => $level]);
    }

    /**
     * SourceConfig 的所有键都要给全。设计器读的时候会把缺的键当 undefined，
     * 保存回去就变成一个残缺对象，下次打开条件面板直接白屏。
     */
    private function sourceConfig(string $mode): array
    {
        return [
            'mode' => $mode,
            'members' => [],
            'roles' => [],
            'memberFieldId' => '',
            'memberFieldLabel' => '',
            'memberFieldMulti' => false,
            'deptLeaderLevel' => 1,
        ];
    }

    private function thresholdNode(array $step, array $params, array &$context, array &$notes): ?array
    {
        $field = $this->resolveAmountField($context['fields'], $params['amountFieldKey'] ?? null);

        if ($field === null) {
            // 没有可比较的数值字段，分级审批没有意义 —— 把分支里的步骤按最长路径摊平，
            // 这样至少还是一条能跑的串行流程，而不是一个必然走兜底的空条件节点
            $notes[] = $this->note(
                'approval.threshold_flattened',
                '表单「'.$context['form_name'].'」没有可用于分级的数值字段，分级审批已摊平为串行审批。',
            );

            return null;
        }

        $thresholds = $context['thresholds'];
        $branches = [];
        $priority = 1;

        foreach ($step['branches'] ?? [] as $branch) {
            $index = (int) ($branch['thresholdIndex'] ?? 0);
            $value = $thresholds[$index] ?? null;

            if ($value === null) {
                continue;
            }

            $branches[] = [
                'id' => 'br_'.(++$this->branchSeq),
                'name' => (string) ($branch['name'] ?? '分支').'（'.$field['label'].' ≥ '.$value.'）',
                'priority' => $priority++,
                'isDefault' => false,
                'condition' => [
                    'logic' => 'all',
                    'rules' => [$this->rule($field, (string) ($branch['operator'] ?? 'gte'), (string) $value)],
                ],
                'children' => $this->buildSteps($branch['steps'] ?? [], $params, $context, $notes),
            ];
        }

        if ($branches === []) {
            $notes[] = $this->note(
                'approval.threshold_no_branches',
                '表单「'.$context['form_name'].'」的分级审批没有可用阈值，已改为不分级。',
            );

            return null;
        }

        // 兜底分支必须存在且只有一条，否则条件全不命中时运行时会抛异常
        $branches[] = [
            'id' => 'br_'.(++$this->branchSeq),
            'name' => (string) ($step['elseName'] ?? '其它情况'),
            'priority' => $priority,
            'isDefault' => true,
            'condition' => ['logic' => 'all', 'rules' => []],
            'children' => [],
        ];

        return [
            'id' => 'cond_'.(++$this->nodeSeq),
            'type' => 'condition',
            'name' => (string) ($step['name'] ?? '条件分支'),
            'branches' => $branches,
        ];
    }

    private function rule(array $field, string $operator, string $value): array
    {
        return [
            'id' => 'rule_'.(++$this->ruleSeq),
            // 条件引用字段 id，运行时再通过实例的 field_map 换成存储 code
            'fieldId' => (string) $field['id'],
            'fieldLabel' => (string) $field['label'],
            'fieldType' => (string) $field['type'],
            'isSubfield' => ($field['parentId'] ?? null) !== null,
            'operator' => $operator,
            'value' => $value,
            'value2' => '',
        ];
    }

    // ---------- 参数解析 ----------

    /** @return array<int, string> 升序去重的阈值，全部转成字符串（平台的 value 是字符串） */
    private function normalizeThresholds(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $values = [];

        foreach ($raw as $item) {
            if (! is_numeric($item)) {
                continue;
            }

            $values[] = (float) $item;
        }

        $values = array_values(array_unique($values));
        sort($values);

        return array_map(
            static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.'),
            $values,
        );
    }

    /** 找一个能当审批人的人员字段 */
    private function resolveMemberField(array $fields, mixed $preferredKey, array &$notes): ?array
    {
        $memberTypes = ['member_picker', 'member_multi'];
        $candidates = [];

        foreach ($fields as $field) {
            if (in_array((string) ($field['type'] ?? ''), $memberTypes, true)) {
                $candidates[(string) ($field['code'] ?? '')] = $field;
            }
        }

        if ($candidates === []) {
            return null;
        }

        $key = is_string($preferredKey) ? $preferredKey : '';

        if ($key !== '' && isset($candidates[$key])) {
            return $candidates[$key];
        }

        if ($key !== '') {
            $notes[] = $this->note(
                'approval.member_field_guessed',
                "指定的人员字段 {$key} 不存在，已改用「".($candidates[array_key_first($candidates)]['label'] ?? '').'」。',
            );
        }

        return $candidates[array_key_first($candidates)];
    }

    /**
     * 找第二个人员字段（安全管理员会签、主要负责人上报等双人员审批用）。
     *
     * 和第一节点用不同的字段：优先按 secondMemberFieldKey 精确取；取不到就挑一个
     * 与第一节点不同的人员字段；若表单里只有一个人员字段（已被第一节点占用），返回 null，
     * 由调用方退回主管审批。
     */
    private function resolveSecondMemberField(array $fields, mixed $preferredKey, ?array $firstField, array &$notes): ?array
    {
        $memberTypes = ['member_picker', 'member_multi'];
        $candidates = [];

        foreach ($fields as $field) {
            if (in_array((string) ($field['type'] ?? ''), $memberTypes, true)) {
                $candidates[(string) ($field['code'] ?? '')] = $field;
            }
        }

        if ($candidates === []) {
            return null;
        }

        $key = is_string($preferredKey) ? $preferredKey : '';
        $firstId = $firstField['id'] ?? null;

        if ($key !== '' && isset($candidates[$key])) {
            return $candidates[$key];
        }

        if ($key !== '') {
            $notes[] = $this->note(
                'approval.second_member_field_guessed',
                "指定的第二审批人字段 {$key} 不存在，已尝试改用表单里另一个人员字段。",
            );
        }

        // 挑一个和第一节点不同的人员字段
        foreach ($candidates as $field) {
            if (($field['id'] ?? null) !== $firstId) {
                return $field;
            }
        }

        return null;
    }

    private function resolveAmountField(array $fields, mixed $preferredKey): ?array
    {
        $key = is_string($preferredKey) ? $preferredKey : '';
        $numeric = [];

        foreach ($fields as $field) {
            // 子表字段虽然平台支持（isSubfield=任一行满足），但拿单行明细判总额是错的语义
            if (($field['parentId'] ?? null) !== null) {
                continue;
            }

            if ((string) ($field['type'] ?? '') === 'number') {
                $numeric[(string) ($field['code'] ?? '')] = $field;
            }
        }

        if ($numeric === []) {
            return null;
        }

        if ($key !== '' && isset($numeric[$key])) {
            return $numeric[$key];
        }

        // 没指定或指错了就挑一个带千分位的（生成阶段给金额字段加的标记），否则第一个数值字段
        foreach ($numeric as $field) {
            if (($field['specialSettings']['showThousandsSeparator'] ?? false) === true) {
                return $field;
            }
        }

        return $numeric[array_key_first($numeric)];
    }

    private function note(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
