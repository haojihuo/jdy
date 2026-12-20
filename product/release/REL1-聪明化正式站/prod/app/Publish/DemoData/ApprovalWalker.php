<?php

namespace App\Publish\DemoData;

use App\Models\AiDemoInstance;
use App\Publish\ImportFailure;
use App\Publish\TenantWriter;
use Illuminate\Support\Facades\Log;

/**
 * 替演示数据把审批走完。
 *
 * 流程表单的栏目一旦启用了审批流，forms-service 对正式提交会自动启流（上游代码，
 * 不动）。不处理的话，每一条演示单都会变成某个真实员工的待办。所以这里以每个
 * 节点审批人的身份逐个办理，直到实例结束：大部分通过，少数在第一个节点驳回，
 * 列表里就有「已通过 / 已驳回」两种真实样子。
 *
 * 只用 approval-runtime 的公开接口；每一步都以任务真正的 assignee 身份发出，
 * 和那个人自己点「同意」留下的轨迹一样。走不完（节点没有人、动作被引擎拒绝、
 * 步数超限）就停下并报告，不回滚表单 —— 那条单留着也是一条可清除的演示数据。
 */
class ApprovalWalker
{
    /** 一条单最多办多少步；正常流程三五步，超过说明在原地打转 */
    public const MAX_STEPS = 20;

    /** 审批意见里写明这是演示数据、不是审批人本人操作（审计 Z-048：留痕必须能和真实审批区分开） */
    public const COMMENT = '【演示数据】系统自动办理，非审批人本人操作';

    /** 实例的终态：到了就不用再办 */
    private const TERMINAL = ['approved', 'rejected', 'revoked'];

    public function __construct(private readonly TenantWriter $writer) {}

    /**
     * @return array{status: string|null, instance_id: int, error: string|null}
     *   status 取 AiDemoInstance::APPROVAL_*；null 表示这条单根本没启流
     */
    public function walk(int $appId, string $formInstanceId, int $initiatorId, bool $reject): array
    {
        try {
            $state = $this->writer->approvalInstanceState($appId, $formInstanceId, $initiatorId);
        } catch (ImportFailure $e) {
            return ['status' => AiDemoInstance::APPROVAL_STUCK, 'instance_id' => 0, 'error' => '查不到审批状态：'.$e->getMessage()];
        }

        $instanceId = $state['instance_id'];

        if ($instanceId <= 0 || $state['status'] === null) {
            return ['status' => null, 'instance_id' => 0, 'error' => null];
        }

        // 发起人身份看单：发起人总能看到完整的 tasks 列表
        $viewer = $state['initiator_id'] > 0 ? $state['initiator_id'] : $initiatorId;
        $status = $state['status'];

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            if (in_array($status, self::TERMINAL, true)) {
                break;
            }

            try {
                $instance = $this->writer->approvalInstance($appId, $instanceId, $viewer);
            } catch (ImportFailure $e) {
                return $this->stuck($instanceId, '读审批实例失败：'.$e->getMessage());
            }

            $status = (string) ($instance['status'] ?? $status);

            if (in_array($status, self::TERMINAL, true)) {
                break;
            }

            $pending = $this->pendingApproveTasks($instance);

            if ($pending === []) {
                return $this->stuck($instanceId, '审批实例状态为 '.$status.' 但没有待办的审批任务（节点可能没有审批人）。');
            }

            /*
             * 默认不冒用别人的身份办理（审计 Z-048）：以前是拿每个待办的审批人 id 当 X-User-Id 去点「通过」，
             * 真实系统里就留下了「某某审批通过」而当事人并没有操作。现在只办理「审批人就是触发演示数据的操作人本人」
             * 的待办；轮到别人审批的单子停在审批中（账本记 running，清除演示数据时会撤回），由真人自己处理。
             * 确实要全自动走完（内部演示环境）可设 AI_DEMO_IMPERSONATE_MEMBERS=true。
             */
            if (! (bool) config('atomic.demo_impersonate_members', false)) {
                $operator = $this->writer->operatorId();
                $pending = array_values(array_filter($pending, static fn (array $t): bool => (int) $t['assignee_id'] === $operator));

                if ($pending === []) {
                    return ['status' => AiDemoInstance::APPROVAL_RUNNING, 'instance_id' => $instanceId, 'error' => null];
                }
            }

            foreach ($pending as $task) {
                $action = $reject && $step === 0 ? 'reject' : 'approve';

                try {
                    $this->writer->approvalAct($appId, $task['id'], $action, $task['assignee_id'], self::COMMENT);
                } catch (ImportFailure $e) {
                    return $this->stuck($instanceId, '办理任务 #'.$task['id'].'（'.$action.'）被拒绝：'.$e->getMessage());
                }

                if ($action === 'reject') {
                    // 驳回即结束，剩下同节点的待办引擎会自己取消
                    break;
                }
            }

            // 下一圈重新读实例：引擎可能已经推进到下一节点，或已结束
        }

        if (! in_array($status, self::TERMINAL, true)) {
            return $this->stuck($instanceId, '办了 '.self::MAX_STEPS.' 步仍未结束（状态 '.$status.'）。');
        }

        return [
            'status' => match ($status) {
                'approved' => AiDemoInstance::APPROVAL_APPROVED,
                'rejected' => AiDemoInstance::APPROVAL_REJECTED,
                default => AiDemoInstance::APPROVAL_REVOKED,
            },
            'instance_id' => $instanceId,
            'error' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $instance
     * @return array<int, array{id: int, assignee_id: int}>
     */
    private function pendingApproveTasks(array $instance): array
    {
        $out = [];

        foreach (is_array($instance['tasks'] ?? null) ? $instance['tasks'] : [] as $task) {
            if (! is_array($task)) {
                continue;
            }

            if (($task['status'] ?? '') !== 'pending' || (string) ($task['task_type'] ?? 'approve') !== 'approve') {
                continue;
            }

            $id = (int) ($task['id'] ?? 0);
            $assignee = (int) ($task['assignee_id'] ?? 0);

            if ($id > 0 && $assignee > 0) {
                $out[] = ['id' => $id, 'assignee_id' => $assignee];
            }
        }

        return $out;
    }

    /** @return array{status: string, instance_id: int, error: string} */
    private function stuck(int $instanceId, string $error): array
    {
        Log::warning('demo data: approval walk stuck', ['instance_id' => $instanceId, 'error' => $error]);

        return ['status' => AiDemoInstance::APPROVAL_STUCK, 'instance_id' => $instanceId, 'error' => $error];
    }
}
