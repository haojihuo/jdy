<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Artifacts\ApprovalFlowBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 审批流规则。
 *
 * 除了图本身的合法性（兜底分支、审批人可解析），还要查两件只有放在整份蓝图里
 * 才看得出来的事：条件引用的字段是不是真在那张表单里，以及流程表单有没有漏配。
 */
class ApprovalRules implements PrecheckRule
{
    /** 平台没实现按角色取审批人，启用时会被直接拒掉 */
    private const UNSUPPORTED_MODES = ['role'];

    public function category(): string
    {
        return PrecheckIssue::CATEGORY_APPROVAL;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        $flows = $blueprint->approvalFlows();
        $report->stat('approval_flows', count($flows));

        $covered = [];

        foreach ($flows as $index => $flow) {
            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $column = $blueprint->findColumn($columnKey);
            $locator = PrecheckIssue::locator('artifacts', [
                'column_key' => $columnKey,
                'artifact_kind' => 'approval_flow',
                'artifact_index' => $index,
            ]);

            if ($column === null) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'approval.column_missing',
                    "有一份审批流挂在已经不存在的栏目 {$columnKey} 上。",
                    '删掉这份审批流，或把目录树里的那个栏目加回来。',
                    $locator,
                ));

                continue;
            }

            $formName = (string) ($column['name'] ?? $columnKey);

            if (($column['node_type'] ?? '') !== 'flow_form') {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'approval.not_flow_form',
                    "表单「{$formName}」不是流程表单，配了审批流也不会触发。",
                    '把这张表单在目录树里改成流程表单，或删掉这份审批流。',
                    $locator,
                ));

                continue;
            }

            if (isset($covered[$columnKey])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'approval.duplicate',
                    "表单「{$formName}」有多份审批流，平台一张表单只能有一份。",
                    '删掉多余的审批流。',
                    $locator,
                ));

                continue;
            }

            $covered[$columnKey] = true;

            // 图本身的合法性交给构建器的校验器，避免两处规则各写一遍慢慢走偏
            foreach (ApprovalFlowBuilder::validate($flow['flow'] ?? [], $formName)->errors() as $issue) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    $issue->code,
                    $issue->message,
                    '回到审批流阶段换一种骨架，或重新填参数。',
                    $locator,
                ));
            }

            $this->checkNodes(
                $flow['flow']['nodes'] ?? [],
                $formName,
                array_column($blueprint->fields($columnKey), null, 'id'),
                $locator,
                $report,
            );
        }

        foreach ($blueprint->flowFormColumns() as $column) {
            $columnKey = (string) ($column['key'] ?? '');

            if (isset($covered[$columnKey])) {
                continue;
            }

            // 流程表单没有审批流，提交后会卡在「待审批」且没有人能审
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'approval.flow_form_uncovered',
                '流程表单「'.($column['name'] ?? $columnKey).'」没有审批流，提交后将无人审批。',
                '给它配一份审批流，或在目录树里改成普通表单。',
                PrecheckIssue::locator('artifacts', ['column_key' => $columnKey, 'artifact_kind' => 'approval_flow']),
            ));
        }
    }

    /**
     * @param  array<int, array>  $nodes
     * @param  array<string, array>  $fieldsById
     */
    private function checkNodes(
        array $nodes,
        string $formName,
        array $fieldsById,
        array $locator,
        PrecheckReport $report,
    ): void {
        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');
            $nodeName = (string) ($node['name'] ?? '');

            if ($type === 'approval') {
                $this->checkApprover($node, $nodeName, $formName, $fieldsById, $locator, $report);

                continue;
            }

            if ($type !== 'condition') {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'approval.node_type_invalid',
                    "表单「{$formName}」的审批流里有一个类型为 {$type} 的节点，平台只支持审批和条件分支。",
                    '回到审批流阶段重新生成。',
                    $locator,
                ));

                continue;
            }

            foreach ($node['branches'] ?? [] as $branch) {
                foreach ($branch['condition']['rules'] ?? [] as $rule) {
                    $fieldId = (string) ($rule['fieldId'] ?? '');

                    if (! isset($fieldsById[$fieldId])) {
                        $report->add(PrecheckIssue::error(
                            $this->category(),
                            'approval.condition_field_missing',
                            "表单「{$formName}」的审批条件引用了本表单里不存在的字段"
                                .(($rule['fieldLabel'] ?? '') !== '' ? "（{$rule['fieldLabel']}）" : '').'。',
                            '改成本表单里存在的字段，或换一种不带条件的审批骨架。',
                            $locator,
                        ));
                    }
                }

                $this->checkNodes($branch['children'] ?? [], $formName, $fieldsById, $locator, $report);
            }
        }
    }

    /** @param array<string, array> $fieldsById */
    private function checkApprover(
        array $node,
        string $nodeName,
        string $formName,
        array $fieldsById,
        array $locator,
        PrecheckReport $report,
    ): void {
        $approver = is_array($node['approver'] ?? null) ? $node['approver'] : [];
        $mode = (string) ($approver['mode'] ?? '');

        if ($mode === '') {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'approval.approver_missing',
                "表单「{$formName}」的节点「{$nodeName}」没有指定审批人。",
                '给这个节点选一种审批人来源。',
                $locator,
            ));

            return;
        }

        if (in_array($mode, self::UNSUPPORTED_MODES, true)) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'approval.mode_unsupported',
                "表单「{$formName}」的节点「{$nodeName}」按角色取审批人，平台还不支持这种方式。",
                '改成按主管层级或按表单人员字段取审批人。',
                $locator,
            ));

            return;
        }

        if ($mode === 'memberField') {
            $fieldId = (string) ($approver['memberFieldId'] ?? '');

            if (! isset($fieldsById[$fieldId])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'approval.member_field_missing',
                    "表单「{$formName}」的节点「{$nodeName}」从人员字段取审批人，但那个字段不在本表单里。",
                    '改成本表单里的人员字段，或换成按主管层级审批。',
                    $locator,
                ));

                return;
            }

            $fieldType = (string) ($fieldsById[$fieldId]['type'] ?? '');

            if (! in_array($fieldType, ['member_picker', 'member_multi'], true)) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'approval.member_field_wrong_type',
                    "节点「{$nodeName}」从字段「".($fieldsById[$fieldId]['label'] ?? '').'」取审批人，但它不是人员字段。',
                    '换成 member_picker 或 member_multi 类型的字段。',
                    $locator,
                ));
            }

            return;
        }

        if ($mode === 'member' && ($approver['members'] ?? []) === []) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'approval.no_members',
                "表单「{$formName}」的节点「{$nodeName}」指定了具体审批人，但名单是空的。",
                '导入后在审批流设计器里选人，或改成按主管层级审批。',
                $locator,
            ));
        }

        if ($mode === 'deptLeader' && (int) ($approver['deptLeaderLevel'] ?? 0) < 1) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'approval.dept_level_invalid',
                "表单「{$formName}」的节点「{$nodeName}」的主管层级必须大于 0。",
                '把主管层级设成 1 或更大。',
                $locator,
            ));
        }
    }
}
