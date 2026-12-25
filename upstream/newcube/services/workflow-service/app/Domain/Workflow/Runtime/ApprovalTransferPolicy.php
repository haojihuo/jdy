<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 转交策略：节点上的转交候选人怎么读、受让人合不合法。
 *
 * 候选人在设计时圈定而不是运行时全员选。受让人接手后完整继承本节点的字段权限——
 * 原审批人能看到什么他就能看到什么——所以放开成全员，等于给每个审批人开了一条
 * 把带隐藏字段的单子甩给任意同事的路，节点上那套字段权限就形同虚设了。
 *
 * 这里只做纯判定，不碰数据库；候选 id 的规范化（平台 user_id / iam_user_id 混存）
 * 交给 ApproverResolver，与审批人走同一套口径。
 */
final class ApprovalTransferPolicy
{
    /**
     * 取节点上配置的转交候选人原始列表。
     *
     * 返回的是设计器存的成员结构，尚未规范成平台 user_id。
     *
     * @param  array<string, mixed>  $node
     * @return list<mixed>
     */
    public function rawCandidates(array $node): array
    {
        $btn = $this->findTransferButton($node);
        if ($btn === null || ($btn['enabled'] ?? false) !== true) {
            return [];
        }

        $candidates = $btn['candidates'] ?? null;

        return is_array($candidates) ? array_values($candidates) : [];
    }

    /**
     * 受让人是否可以接手。
     *
     * @param  list<int>  $candidateIds  已规范为平台 user_id 的候选人
     * @param  list<int>  $nodeAssigneeIds  本节点当前还在办的审批人
     *
     * @throws \InvalidArgumentException
     */
    public function assertAssignable(
        array $candidateIds,
        int $assigneeId,
        int $actorId,
        array $nodeAssigneeIds,
    ): void {
        if ($assigneeId <= 0) {
            throw new \InvalidArgumentException('assignee_id is required for transfer');
        }
        if ($assigneeId === $actorId) {
            throw new \InvalidArgumentException('不能转交给自己');
        }
        if (! in_array($assigneeId, $candidateIds, true)) {
            throw new \InvalidArgumentException('该节点未把此人设为转交候选人');
        }

        // 会签下转给同节点已在办的人，会让他手上出现两条待办、汇聚时也算两票；
        // 或签下则是白白多一条指向同一个人的任务。两种都不该放行。
        if (in_array($assigneeId, $nodeAssigneeIds, true)) {
            throw new \InvalidArgumentException('此人已是本节点的审批人，无需转交');
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    private function findTransferButton(array $node): ?array
    {
        $buttons = is_array($node['buttons'] ?? null) ? $node['buttons'] : [];
        foreach ($buttons as $btn) {
            if (is_array($btn) && ($btn['key'] ?? '') === 'transfer') {
                return $btn;
            }
        }

        return null;
    }
}
