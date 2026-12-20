<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Domain\Workflow\Runtime\FlowTreeNavigator;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（P4 审批兜底）：给 ApprovalRuntimeEngine 用的 trait（要用它的私有方法）。
 *
 * 条件分支一条都不符合、又没有「其他情况」时，流程停在这个条件节点上，状态「暂停」：
 * 发起人能撤回（暂停态本来就允许），管理员能指定走哪一条，或退回给发起人。
 * 提交 / 重新提交时不留「暂停」：由 ApprovalRuntimeService 调 jdy2FailIfNoBranch 抛出中文原因，整个事务回滚。
 */
trait NoBranchHandling
{
    /** @param array<string, mixed> $node */
    private function jdy2PauseNoBranch(
        string $conn,
        int $systemId,
        object $instance,
        array $node,
        ?string $parentNodeId,
        ?string $branchId,
    ): string {
        $instanceId = (int) $instance->id;
        $nodeId = (string) ($node['id'] ?? '');
        $reason = FormulaValues::unverifiedIn($instance, $node) !== [] ? FormulaValues::REASON : 'no_branch_matched';

        $this->upsertNodeRun($conn, $systemId, $instanceId, [
            'node_id' => $nodeId,
            'node_type' => 'condition',
            'node_name' => (string) ($node['name'] ?? '条件分支'),
            'parent_node_id' => $parentNodeId,
            'branch_id' => $branchId,
            'status' => 'paused',
            'result_payload' => ['reason' => $reason],
            'started_at' => now(),
        ]);
        DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->where('id', $instanceId)
            ->update([
                'status' => 'paused',
                'current_node_id' => $nodeId,
                'current_path' => json_encode(['parent_node_id' => $parentNodeId, 'branch_id' => $branchId, 'node_id' => $nodeId], JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        $this->logAction($conn, $systemId, $instanceId, null, 0, 'node_paused', $nodeId, null, ['reason' => $reason]);

        return 'waiting';
    }

    /** 提交、重新提交时用：停在条件分支上就抛出来，让外面的事务整个回滚 */
    public function jdy2FailIfNoBranch(string $conn, int $systemId, int $instanceId): void
    {
        $instance = $this->reloadInstance($conn, $systemId, $instanceId);
        $node = $this->jdy2StuckCondition($instance);
        if ($node !== null) {
            if (FormulaValues::unverifiedIn($instance, $node) !== []) {
                throw new NoBranchMatched(FormulaValues::message($node));
            }
            throw new NoBranchMatched('填写的内容不符合流转里'.BranchCoverage::label($node)
                .'的任何一种情况，流程不知道该交给谁审批。请检查填写的内容；内容没有问题的话，请联系管理员在流转里补上「其他情况」');
        }
    }

    /** @return array<string, mixed>|null 暂停在哪个条件节点上；不是因为条件分支停的返回 null */
    public function jdy2StuckCondition(object $instance): ?array
    {
        if ((string) $instance->status !== 'paused' || (string) ($instance->current_node_id ?? '') === '') {
            return null;
        }
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $node = FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], (string) $instance->current_node_id);

        return is_array($node) && ($node['type'] ?? '') === 'condition' ? $node : null;
    }

    /** 走不动了：暂停的；或者老版本留下的「进行中」却没有当前节点、也没有任何人的待办 */
    public function jdy2IsStuck(string $conn, int $systemId, object $instance): bool
    {
        if ((string) $instance->status === 'paused') {
            return true;
        }

        return (string) $instance->status === 'running'
            && (string) ($instance->current_node_id ?? '') === ''
            && ! DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                ->where('instance_id', (int) $instance->id)
                ->whereIn('task_type', ['approve', 'resubmit'])
                ->whereIn('status', self::OPEN_STATUSES)
                ->exists();
    }

    /**
     * 管理员处理走不动的单子。权限由网关核对（维护权限 + 该系统在可搭建范围内）。
     *
     * @param  'branch'|'return'  $action
     * @return array{instance_status: string}
     */
    public function jdy2ResolveStuck(
        string $conn,
        int $systemId,
        object $instance,
        int $actorId,
        string $action,
        string $branchId,
        ?string $comment,
    ): array {
        if (! $this->jdy2IsStuck($conn, $systemId, $instance)) {
            throw new \InvalidArgumentException('这张单子已经有人处理过了，请刷新后再看');
        }
        $instanceId = (int) $instance->id;
        $nodeId = (string) ($instance->current_node_id ?? '');

        if ($action === 'return') {
            if ($nodeId !== '') {
                $this->completeNodeRun($conn, $systemId, $instanceId, $nodeId, 'returned', 'rollback');
            }
            $this->logAction($conn, $systemId, $instanceId, null, $actorId, 'admin_return', $nodeId !== '' ? $nodeId : null, self::TARGET_INITIATOR, ['comment' => $comment]);
            $this->returnToInitiator($conn, $systemId, $instance, $nodeId, 'restart');

            return ['instance_status' => 'returned'];
        }

        $node = $this->jdy2StuckCondition($instance);
        if ($node === null) {
            throw new \InvalidArgumentException('这张单子不是停在条件分支上，只能退回给发起人');
        }
        $branch = null;
        foreach ((array) ($node['branches'] ?? []) as $candidate) {
            if (is_array($candidate) && $branchId !== '' && (string) ($candidate['id'] ?? '') === $branchId) {
                $branch = $candidate;
            }
        }
        if ($branch === null) {
            throw new \InvalidArgumentException('请选择这个条件分支里的一条路');
        }

        $loc = FlowTreeNavigator::locate($this->decodeJson($instance->flow_snapshot)['nodes'], $nodeId);
        DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->where('id', $instanceId)
            ->update(['status' => 'running', 'current_node_id' => null, 'updated_at' => now()]);
        $this->upsertNodeRun($conn, $systemId, $instanceId, [
            'node_id' => $nodeId,
            'node_type' => 'condition',
            'node_name' => (string) ($node['name'] ?? '条件分支'),
            'parent_node_id' => $loc['parent_node_id'],
            'branch_id' => $loc['branch_id'],
            'status' => 'matched',
            'matched_branch_id' => $branchId,
            'match_detail' => ['matched' => true, 'via' => 'admin', 'actor_id' => $actorId, 'branch_id' => $branchId, 'rules' => []],
            'started_at' => now(),
            'ended_at' => now(),
        ]);
        $this->logAction($conn, $systemId, $instanceId, null, $actorId, 'admin_branch', $nodeId, $branchId, ['comment' => $comment]);

        $fresh = $this->reloadInstance($conn, $systemId, $instanceId);
        $children = is_array($branch['children'] ?? null) ? $branch['children'] : [];
        if ($this->advanceChain($conn, $systemId, $fresh, $children, 0, $nodeId, $branchId) === 'approved') {
            $this->continueAfterNode($conn, $systemId, $this->reloadInstance($conn, $systemId, $instanceId), $nodeId);
        }

        return ['instance_status' => (string) $this->reloadInstance($conn, $systemId, $instanceId)->status];
    }
}
