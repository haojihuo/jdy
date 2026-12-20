<?php

namespace App\Console\Commands;

use App\Domain\Workflow\ApprovalFlowService;
use App\Domain\Workflow\Runtime\ApprovalRuntimeService;
use Illuminate\Console\Command;

/**
 * 本地冒烟：写入测试审批模板 → 启流 → 同意 → 校验实例结束。
 */
class ApprovalRuntimeSmokeCommand extends Command
{
    protected $signature = 'approval:smoke
        {--company=1 : 租户公司 id}
        {--system=1 : 系统 id}
        {--column=91001 : 测试栏目 id（避免污染业务栏目）}
        {--approver=1 : 审批人 user id}';

    protected $description = 'Smoke test approval runtime: start → approve → approved';

    public function handle(ApprovalFlowService $templates, ApprovalRuntimeService $runtime): int
    {
        $companyId = (int) $this->option('company');
        $systemId = (int) $this->option('system');
        $columnId = (int) $this->option('column');
        $approverId = (int) $this->option('approver');
        $initiatorId = 99;

        $flow = [
            'nodes' => [
                [
                    'id' => 'appr_smoke_1',
                    'type' => 'approval',
                    'name' => '冒烟审核',
                    'approver' => [
                        'mode' => 'member',
                        'members' => [['id' => (string) $approverId, 'name' => 'approver']],
                        'roles' => [],
                        'memberFieldId' => '',
                        'memberFieldLabel' => '',
                        'memberFieldMulti' => false,
                        'deptLeaderLevel' => 1,
                        'strategy' => 'any',
                    ],
                    'cc' => [
                        'mode' => 'member',
                        'members' => [],
                        'roles' => [],
                        'memberFieldId' => '',
                        'memberFieldLabel' => '',
                        'memberFieldMulti' => false,
                        'deptLeaderLevel' => 1,
                    ],
                    'fields' => [],
                    'buttons' => [
                        ['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true],
                        ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => true],
                    ],
                    'advanced' => [
                        'autoApprove' => [],
                        'emptyPolicy' => 'skip',
                        'emptyPolicyMembers' => [],
                    ],
                ],
                [
                    'id' => 'cond_smoke_1',
                    'type' => 'condition',
                    'name' => '条件',
                    'branches' => [
                        [
                            'id' => 'br_gt',
                            'name' => '金额>0',
                            'priority' => 1,
                            'isDefault' => false,
                            'condition' => [
                                'logic' => 'all',
                                'rules' => [[
                                    'id' => 'r1',
                                    'fieldId' => 'amount',
                                    'fieldLabel' => '金额',
                                    'fieldType' => 'number',
                                    'isSubfield' => false,
                                    'operator' => 'gt',
                                    'value' => '0',
                                    'value2' => '',
                                ]],
                            ],
                            'children' => [
                                [
                                    'id' => 'appr_smoke_2',
                                    'type' => 'approval',
                                    'name' => '二级审核',
                                    'approver' => [
                                        'mode' => 'member',
                                        'members' => [['id' => (string) $approverId, 'name' => 'approver']],
                                        'roles' => [],
                                        'memberFieldId' => '',
                                        'memberFieldLabel' => '',
                                        'memberFieldMulti' => false,
                                        'deptLeaderLevel' => 1,
                                        'strategy' => 'all',
                                    ],
                                    'cc' => [
                                        'mode' => 'member',
                                        'members' => [],
                                        'roles' => [],
                                        'memberFieldId' => '',
                                        'memberFieldLabel' => '',
                                        'memberFieldMulti' => false,
                                        'deptLeaderLevel' => 1,
                                    ],
                                    'fields' => [],
                                    'buttons' => [
                                        ['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true],
                                        ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => true],
                                    ],
                                    'advanced' => [
                                        'autoApprove' => [],
                                        'emptyPolicy' => 'skip',
                                        'emptyPolicyMembers' => [],
                                    ],
                                ],
                            ],
                        ],
                        [
                            'id' => 'br_else',
                            'name' => '其它',
                            'priority' => 2,
                            'isDefault' => true,
                            'condition' => ['logic' => 'all', 'rules' => []],
                            'children' => [],
                        ],
                    ],
                ],
            ],
        ];

        $this->info('Saving & enabling smoke approval flow...');
        $saved = $templates->save($companyId, $initiatorId, $systemId, $columnId, $flow, null);
        $enabled = $templates->enable($companyId, $initiatorId, $systemId, (int) $saved['id']);
        $this->line('flow version id='.$enabled['id'].' status='.$enabled['status']);

        $formInstanceId = 'smoke_'.date('YmdHis');
        // 表单结构版本号只验证能原样存下并回读，不要求真实存在
        $formDefinitionId = 9900001;
        $this->info("Starting runtime for form_instance_id={$formInstanceId}...");
        $started = $runtime->start(
            $companyId,
            $initiatorId,
            $systemId,
            $columnId,
            $formInstanceId,
            ['amount' => 10],
            [],
            $formDefinitionId
        );

        if (! empty($started['skipped'])) {
            $this->error('start skipped: '.($started['reason'] ?? ''));

            return self::FAILURE;
        }

        $instance = $started['instance'] ?? null;
        if (! is_array($instance)) {
            $this->error('no instance returned');

            return self::FAILURE;
        }

        // 老租户的实例表是惰性补列的，这里同时验证补列生效
        if ((int) ($instance['form_definition_id'] ?? 0) !== $formDefinitionId) {
            $this->error('form_definition_id not persisted: '.json_encode($instance['form_definition_id'] ?? null));

            return self::FAILURE;
        }

        $instanceId = (int) $instance['id'];
        $this->line('instance id='.$instanceId.' status='.$instance['status']);
        $this->line('tasks='.json_encode($instance['tasks'] ?? [], JSON_UNESCAPED_UNICODE));

        $pending = array_values(array_filter(
            $instance['tasks'] ?? [],
            static fn ($t) => ($t['status'] ?? '') === 'pending'
        ));
        if ($pending === []) {
            $this->error('expected pending task after start');

            return self::FAILURE;
        }

        // 同意第一节点
        $task1 = $pending[0];
        $this->info('Approving task #'.$task1['id'].' (node '.$task1['node_id'].')...');
        $act1 = $runtime->actOnTask($companyId, $systemId, (int) $task1['id'], $approverId, 'approve', 'smoke ok 1');
        $this->line('after approve1: instance_status='.$act1['instance_status']);

        $inst2 = $runtime->getInstance($companyId, $systemId, $instanceId, $initiatorId);
        $pending2 = array_values(array_filter(
            $inst2['tasks'] ?? [],
            static fn ($t) => ($t['status'] ?? '') === 'pending'
        ));

        if (($act1['instance_status'] ?? '') === 'approved') {
            $this->info('Instance already approved (no second node). OK');

            return self::SUCCESS;
        }

        if ($pending2 === []) {
            $this->error('expected second pending task after condition branch');
            $this->line(json_encode($inst2['node_runs'] ?? [], JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }

        $task2 = $pending2[0];
        $this->info('Approving task #'.$task2['id'].' (node '.$task2['node_id'].')...');
        $act2 = $runtime->actOnTask($companyId, $systemId, (int) $task2['id'], $approverId, 'approve', 'smoke ok 2');
        $this->line('after approve2: instance_status='.$act2['instance_status']);

        if (($act2['instance_status'] ?? '') !== 'approved') {
            $this->error('expected final status approved');

            return self::FAILURE;
        }

        $this->info('SMOKE PASS: start → condition → two approvals → approved');

        return self::SUCCESS;
    }
}
