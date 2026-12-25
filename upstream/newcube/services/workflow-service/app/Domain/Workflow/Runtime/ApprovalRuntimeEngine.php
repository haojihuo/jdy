<?php

namespace App\Domain\Workflow\Runtime;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 审批推进引擎：条件瞬时求值 + 审批节点建任务 + 同意/拒绝汇聚。
 */
final class ApprovalRuntimeEngine
{
    /**
     * 退回到发起人时的目标标识。
     *
     * 发起环节不是流程快照里的节点（type=start 的节点推进时直接跳过，不建 node_run），
     * 用一个不会与节点 id 冲突的哨兵值表示，避免为了退回硬造一个假节点。
     */
    public const TARGET_INITIATOR = ApprovalRollbackPolicy::TARGET_INITIATOR;

    public function __construct(
        private readonly ConditionEvaluator $conditions,
        private readonly ApproverResolver $approvers,
        private readonly ApprovalRollbackPolicy $rollbackPolicy = new ApprovalRollbackPolicy,
        private readonly ApprovalRevokePolicy $revokePolicy = new ApprovalRevokePolicy,
        private readonly ApprovalTransferPolicy $transferPolicy = new ApprovalTransferPolicy,
        private readonly ApprovalOrderPolicy $orderPolicy = new ApprovalOrderPolicy,
        private readonly ApprovalAddSignPolicy $addSignPolicy = new ApprovalAddSignPolicy,
        private readonly ApprovalAutoApprovePolicy $autoApprovePolicy = new ApprovalAutoApprovePolicy,
        private readonly ApprovalEmptyApproverPolicy $emptyApproverPolicy = new ApprovalEmptyApproverPolicy,
        private readonly ApprovalDeptScope $deptScope = new ApprovalDeptScope,
    ) {}

    /** 加签任务的等待态与在办态：后加签落库即 queued，等发起加签的人处理完才转 pending */
    private const OPEN_STATUSES = ['pending', 'queued'];

    use \App\Jdy2\NoBranchHandling; // jdy2-p4: pause when no branch matches

    use \App\Jdy2\FlowKindEngine; // jdy2-r4: deadlines and reminders

    /**
     * 自动通过的已办任务用它，不复用 approve。
     *
     * 这条同意不是人点的。撤回规则要判「有没有人真的看过这张单子」、轨迹要说清这一步
     * 是系统给的，两处都得分得出来；混进 approve 里就再也拆不开了。
     */
    private const ACTION_AUTO_APPROVE = 'auto_approve';

    /** 正常往前推进到这个节点 */
    private const ENTRY_FORWARD = 'forward';

    /** 被退回打回到这个节点 */
    private const ENTRY_ROLLBACK = 'rollback';

    /** 退回给发起人、他改完重新提交后回到这个节点 */
    private const ENTRY_RESUME = 'resume';

    /**
     * 待办的来源：这条待办为什么落到他手上。常规轮到他审时为空。
     *
     * 光看任务行分不出「轮到我审」和「被人打回来了」——两者都是一条 pending 的审批任务，
     * 节点、字段权限、可用按钮全都一样。待办列表要把它们分开，就得在建任务时记下来。
     */
    private const SOURCE_ROLLBACK = 'rollback';

    private const SOURCE_TRANSFER = 'transfer';

    /**
     * 从主链下标 $fromIndex 开始推进；若停在审批节点则返回 waiting。
     *
     * @return 'waiting'|'approved'|'rejected'
     */
    public function advanceMain(
        string $conn,
        int $systemId,
        object $instance,
        int $fromIndex = 0,
        ?string $parentNodeId = null,
        ?string $branchId = null,
    ): string {
        $snapshot = $this->decodeJson($instance->flow_snapshot);
        $nodes = is_array($snapshot['nodes'] ?? null) ? $snapshot['nodes'] : [];

        return $this->advanceChain(
            $conn,
            $systemId,
            $instance,
            $nodes,
            $fromIndex,
            $parentNodeId,
            $branchId
        );
    }

    /**
     * 完成某审批节点后，从该节点的下一位置继续。
     *
     * @return 'waiting'|'approved'|'rejected'
     */
    public function continueAfterNode(string $conn, int $systemId, object $instance, string $completedNodeId): string
    {
        $snapshot = $this->decodeJson($instance->flow_snapshot);
        $nodes = is_array($snapshot['nodes'] ?? null) ? $snapshot['nodes'] : [];
        $loc = FlowTreeNavigator::locate($nodes, $completedNodeId);
        if ($loc === null) {
            throw new \InvalidArgumentException('completed node not found in flow snapshot: '.$completedNodeId);
        }

        $nextIndex = $loc['index'] + 1;
        $result = $this->advanceChain(
            $conn,
            $systemId,
            $instance,
            $loc['chain'],
            $nextIndex,
            $loc['parent_node_id'],
            $loc['branch_id']
        );

        // 分支 children 走完 → 继续条件节点之后的主链/父链
        if ($result === 'approved' && $loc['parent_node_id'] !== null) {
            $fresh = $this->reloadInstance($conn, $systemId, (int) $instance->id);
            if ((string) $fresh->status !== 'running') {
                return (string) $fresh->status === 'rejected' ? 'rejected' : 'approved';
            }

            return $this->continueAfterNode($conn, $systemId, $fresh, $loc['parent_node_id']);
        }

        return $result;
    }

    /**
     * @param  list<array>  $chain
     * @return 'waiting'|'approved'|'rejected'
     */
    private function advanceChain(
        string $conn,
        int $systemId,
        object $instance,
        array $chain,
        int $fromIndex,
        ?string $parentNodeId,
        ?string $branchId,
    ): string {
        $values = ApprovalFormValues::fromInstance($instance);
        $initiatorId = (int) $instance->initiator_id;

        for ($i = $fromIndex; $i < count($chain); $i++) {
            $node = $chain[$i] ?? null;
            if (! is_array($node)) {
                continue;
            }
            $type = (string) ($node['type'] ?? '');
            $nodeId = (string) ($node['id'] ?? '');

            if ($type === 'condition') {
                try { // jdy2-p4: no branch
                    $matched = $this->conditions->matchBranch($this->deptScope->expandConditionNode($conn, $node), $values);
                } catch (\App\Jdy2\NoBranchMatched) {
                    return $this->jdy2PauseNoBranch($conn, $systemId, $instance, $node, $parentNodeId, $branchId);
                }
                $branch = $matched['branch'];
                $this->upsertNodeRun($conn, $systemId, (int) $instance->id, [
                    'node_id' => $nodeId,
                    'node_type' => 'condition',
                    'node_name' => (string) ($node['name'] ?? '条件分支'),
                    'parent_node_id' => $parentNodeId,
                    'branch_id' => $branchId,
                    'status' => 'matched',
                    'matched_branch_id' => (string) ($branch['id'] ?? ''),
                    'match_detail' => $matched['detail'],
                    'started_at' => now(),
                    'ended_at' => now(),
                ]);
                $this->logAction($conn, $systemId, (int) $instance->id, null, 0, 'condition_matched', $nodeId, (string) ($branch['id'] ?? ''), [
                    'detail' => $matched['detail'],
                ]);

                $children = is_array($branch['children'] ?? null) ? $branch['children'] : [];
                $childResult = $this->advanceChain(
                    $conn,
                    $systemId,
                    $instance,
                    $children,
                    0,
                    $nodeId,
                    (string) ($branch['id'] ?? '')
                );
                if ($childResult === 'waiting' || $childResult === 'rejected') {
                    return $childResult;
                }
                // 子链通过 → 继续本链下一节点
                $instance = $this->reloadInstance($conn, $systemId, (int) $instance->id);

                continue;
            }

            if ($type === 'approval') {
                return $this->enterApprovalNode(
                    $conn,
                    $systemId,
                    $instance,
                    $node,
                    $values,
                    $initiatorId,
                    $parentNodeId,
                    $branchId
                );
            }
        }

        // 当前链耗尽
        if ($parentNodeId === null) {
            $this->finishInstance($conn, $systemId, (int) $instance->id, 'approved', null);

            return 'approved';
        }

        // 子链耗尽：返回 approved，由 continueAfterNode / 父循环继续
        return 'approved';
    }

    /**
     * @param  string  $entry  怎么走到这个节点的：ENTRY_FORWARD / ENTRY_ROLLBACK / ENTRY_RESUME
     * @return 'waiting'|'approved'|'rejected'
     */
    private function enterApprovalNode(
        string $conn,
        int $systemId,
        object $instance,
        array $node,
        ApprovalFormValues $values,
        int $initiatorId,
        ?string $parentNodeId,
        ?string $branchId,
        string $entry = self::ENTRY_FORWARD,
    ): string {
        $nodeId = (string) ($node['id'] ?? '');
        $nodeName = (string) ($node['name'] ?? '审核节点');
        $approverCfg = is_array($node['approver'] ?? null) ? $node['approver'] : [];
        $strategy = (string) ($approverCfg['strategy'] ?? 'all');
        if (! in_array($strategy, ['all', 'any', 'order'], true)) {
            $strategy = 'all';
        }

        $assignees = $this->approvers->resolve($approverCfg, $initiatorId, $values, $conn);
        $advanced = is_array($node['advanced'] ?? null) ? $node['advanced'] : [];
        $emptyPolicy = $this->emptyApproverPolicy->normalize($advanced['emptyPolicy'] ?? null);

        if ($assignees === [] && $this->emptyApproverPolicy->usesFallbackMembers($emptyPolicy)) {
            $assignees = $this->approvers->resolve([
                'mode' => 'member',
                'members' => $advanced['emptyPolicyMembers'] ?? [],
            ], $initiatorId, $values, $conn);
        }

        // 兜底之后还是没人，这一节就得在这儿了断。以前只拦住了 skip / toAdmin / pause 三种取值，
        // 「转交给指定成员」而那些成员也解析不出来时会漏下去，带着空名单建不出任何任务
        if ($assignees === []) {
            return $this->settleEmptyApproverNode(
                $conn, $systemId, $instance, $nodeId, $nodeName,
                $strategy, $parentNodeId, $branchId, $emptyPolicy
            );
        }

        $this->upsertNodeRun($conn, $systemId, (int) $instance->id, [
            'node_id' => $nodeId,
            'node_type' => 'approval',
            'node_name' => $nodeName,
            'parent_node_id' => $parentNodeId,
            'branch_id' => $branchId,
            'status' => 'active',
            'assignee_ids' => $assignees,
            'strategy' => $strategy,
            'started_at' => now(),
            'ended_at' => null,
        ]);

        $tasksTable = ApprovalRuntimeSchema::tasksTable($systemId);

        // 退回和重提都是「这一节得有人再看一遍」，自动审批一律不套用；
        // 但只有被打回来的那一次才算退回来源——重提是发起人改好了送回来，
        // 对这位审批人来说是他要的东西回来了，不是有人把单子甩给他
        $autoTargets = $entry === self::ENTRY_FORWARD
            ? $this->autoApproveTargets($conn, $systemId, $instance, $node, $assignees)
            : [];
        $source = $entry === self::ENTRY_ROLLBACK ? self::SOURCE_ROLLBACK : null;

        // 自动通过可能把这一节当场消化完。结论只能由刚才建任务这一步给出：查表看「有没有
        // 自动通过的已办」会把退回前那一轮的记录一并算进来，重进的节点会凭空又过一次。
        if ($strategy === 'order') {
            // 依次审批只建当前这一位的待办，剩下的等前一位处理完再建（见 activateNextOrderApprover）。
            // 全建出来的话，还没轮到的人会在待办里看到一条点开就报错的单子。
            // 完整名单已经记在上面的 node_run.assignee_ids 里，不会丢。
            $settled = ! $this->fillOrderQueue(
                $conn, $systemId, (int) $instance->id, $nodeId, $nodeName, $assignees, 0, $autoTargets, $source
            );
        } else {
            $seq = 1;
            foreach ($assignees as $uid) {
                $this->insertApproveTask(
                    $conn,
                    $systemId,
                    (int) $instance->id,
                    $nodeId,
                    $nodeName,
                    (int) $uid,
                    $seq,
                    $autoTargets[(int) $uid] ?? null,
                    $source
                );
                $seq++;
            }

            // 或签一人成事，会签要名单上的人全都自动通过
            $settled = $strategy === 'any'
                ? $autoTargets !== []
                : ! $this->openApproveTasks($conn, $systemId, (int) $instance->id, $nodeId)->exists();
        }

        $ccCfg = is_array($node['cc'] ?? null) ? $node['cc'] : [];
        $ccUserIds = $this->approvers->resolve($ccCfg, $initiatorId, $values, $conn);
        foreach ($ccUserIds as $ccUid) {
            // 抄送只读知会：落库即为 done，不参与同意/拒绝汇聚
            DB::connection($conn)->table($tasksTable)->insert([
                'instance_id' => (int) $instance->id,
                'node_id' => $nodeId,
                'node_name' => $nodeName,
                'assignee_id' => $ccUid,
                'task_type' => 'cc',
                'status' => 'done',
                'seq' => 0,
                'completed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->where('id', (int) $instance->id)
            ->update([
                'current_node_id' => $nodeId,
                'current_path' => json_encode([
                    'parent_node_id' => $parentNodeId,
                    'branch_id' => $branchId,
                    'node_id' => $nodeId,
                ], JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

        $this->logAction($conn, $systemId, (int) $instance->id, null, 0, 'node_activated', null, $nodeId, [
            'assignees' => $assignees,
            'cc_user_ids' => $ccUserIds,
            'strategy' => $strategy,
            'auto_approved' => array_keys($autoTargets),
        ]);

        // 这一节已被自动通过消化完，就不能停在这儿等一个永远不会来的动作。
        // 抄送在上面已经建好：这一节确实执行过，知会不因为走得快就省掉。
        if ($settled) {
            // 或签下其余待办照或签的老规矩作废，别留在别人手上变成指向已完结节点的孤儿
            $this->openApproveTasks($conn, $systemId, (int) $instance->id, $nodeId)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);

            $this->completeNodeRun($conn, $systemId, (int) $instance->id, $nodeId, 'approved', 'approve');

            return $this->continueAfterNode(
                $conn, $systemId, $this->reloadInstance($conn, $systemId, (int) $instance->id), $nodeId
            );
        }

        return 'waiting';
    }

    /**
     * 解析不出审批人时给这一节一个了断：跳过，或者把整条流程停下来。
     *
     * @return 'waiting'|'approved'|'rejected'
     */
    private function settleEmptyApproverNode(
        string $conn,
        int $systemId,
        object $instance,
        string $nodeId,
        ?string $nodeName,
        string $strategy,
        ?string $parentNodeId,
        ?string $branchId,
        string $emptyPolicy,
    ): string {
        $instanceId = (int) $instance->id;
        $reason = $this->emptyApproverPolicy->reasonFor($emptyPolicy);
        $paused = $this->emptyApproverPolicy->unresolvedOutcome($emptyPolicy)
            === ApprovalEmptyApproverPolicy::PAUSE;

        $this->upsertNodeRun($conn, $systemId, $instanceId, [
            'node_id' => $nodeId,
            'node_type' => 'approval',
            'node_name' => $nodeName,
            'parent_node_id' => $parentNodeId,
            'branch_id' => $branchId,
            'status' => $paused ? 'paused' : 'skipped',
            'assignee_ids' => [],
            'strategy' => $strategy,
            'result_action' => $paused ? null : 'skip',
            'result_payload' => ['reason' => $reason],
            'started_at' => now(),
            'ended_at' => $paused ? null : now(),
        ]);

        if (! $paused) {
            $this->logAction($conn, $systemId, $instanceId, null, 0, 'node_skipped', $nodeId, null, [
                'reason' => $reason,
            ]);

            return $this->continueAfterNode(
                $conn, $systemId, $this->reloadInstance($conn, $systemId, $instanceId), $nodeId
            );
        }

        DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->where('id', $instanceId)
            ->update([
                'status' => 'paused',
                'current_node_id' => $nodeId,
                'updated_at' => now(),
            ]);

        // 暂停以前一条流水都不写，事后只能靠猜是卡在哪、为什么卡。跳过是写的，两边口径要一致
        $this->logAction($conn, $systemId, $instanceId, null, 0, 'node_paused', $nodeId, null, [
            'reason' => $reason,
        ]);

        return 'waiting';
    }

    /** 本节点还没了结的审批待办（含还没激活的后加签） */
    private function openApproveTasks(string $conn, int $systemId, int $instanceId, string $nodeId): Builder
    {
        return DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->where('task_type', 'approve')
            ->whereIn('status', self::OPEN_STATUSES);
    }

    /**
     * 建一条审批待办；$autoReason 非空表示这一位不用真人处理，落库即为同意。
     *
     * @param  ?string  $source  待办来源，见 SOURCE_* 常量；常规轮到他审时传 null
     */
    private function insertApproveTask(
        string $conn,
        int $systemId,
        int $instanceId,
        string $nodeId,
        ?string $nodeName,
        int $assigneeId,
        int $seq,
        ?string $autoReason,
        ?string $source = null,
    ): void {
        $auto = $autoReason !== null;

        $taskId = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))->insertGetId([
            'instance_id' => $instanceId,
            'node_id' => $nodeId,
            'node_name' => $nodeName,
            'assignee_id' => $assigneeId,
            'task_type' => 'approve',
            'status' => $auto ? 'done' : 'pending',
            'action' => $auto ? self::ACTION_AUTO_APPROVE : null,
            // 理由落在意见里：轨迹和详情都读这一栏，不必为了一句说明再开一列
            'comment' => $autoReason,
            'seq' => $seq,
            'source' => $source,
            'completed_at' => $auto ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (! $auto) {
            return;
        }

        // 动作归到这个人名下：这一票代表的是他的意见，只是不必再劳他点一次
        $this->logAction(
            $conn, $systemId, $instanceId, (int) $taskId, $assigneeId,
            self::ACTION_AUTO_APPROVE, $nodeId, null, ['reason' => $autoReason]
        );
    }

    /**
     * 依次审批：从名册第 $fromSeq 位之后往下建待办，路上遇到自动通过的人就直接记同意再往后走。
     *
     * 自动通过的人不占「轮到谁」的位置——他要是占着，后面的人得等一个不会发生的动作。
     *
     * @param  list<mixed>  $roster
     * @param  array<int, string>  $autoTargets  user_id => 自动通过理由
     * @param  ?string  $source  待办来源，见 SOURCE_* 常量
     * @return bool 建出了一条要真人处理的待办返回 true；名册走到头返回 false（这一节可以过了）
     */
    private function fillOrderQueue(
        string $conn,
        int $systemId,
        int $instanceId,
        string $nodeId,
        ?string $nodeName,
        array $roster,
        int $fromSeq,
        array $autoTargets,
        ?string $source = null,
    ): bool {
        // seq 从 1 起，下标即 seq-1，所以「第 fromSeq 位之后」正好是下标 fromSeq
        $index = $fromSeq;

        while (($next = $this->orderPolicy->approverFrom($roster, $index)) !== null) {
            $reason = $autoTargets[$next['user_id']] ?? null;
            $this->insertApproveTask(
                $conn, $systemId, $instanceId, $nodeId, $nodeName, $next['user_id'], $next['seq'], $reason, $source
            );

            if ($reason === null) {
                return true;
            }

            $index = $next['seq'];
        }

        return false;
    }

    /**
     * 这一节点上哪些人不用真人再点一次同意。
     *
     * @param  array<string, mixed>  $node
     * @param  list<mixed>  $assignees
     * @return array<int, string> user_id => 自动通过理由
     */
    private function autoApproveTargets(
        string $conn,
        int $systemId,
        object $instance,
        array $node,
        array $assignees,
    ): array {
        $rules = $this->autoApprovePolicy->rulesOf($node);
        if ($rules === [] || $assignees === []) {
            return [];
        }

        $previous = $this->autoApprovePolicy->needsPreviousHandlers($rules)
            ? $this->previousNodeHandlers($conn, $systemId, (int) $instance->id, (string) ($node['id'] ?? ''))
            : [];

        return $this->autoApprovePolicy->targets(
            array_values($assignees),
            $rules,
            (int) $instance->initiator_id,
            $previous
        );
    }

    /**
     * 上一个走完的审批节点里，实际给出同意的那些人。
     *
     * 取实际处理人而不是节点上配的审批人：转交之后单子在受让人手里，原审批人压根没看过
     * 这张单子，不该因为挂过名就在下一节点被自动通过。
     *
     * 「上一个」按结束时间取，不按 node_run 的 id：退回会让节点重跑一轮，
     * 按 id 排出来的是各节点第一次进入的先后，和这张单子实际走过的顺序对不上。
     *
     * @return list<int>
     */
    private function previousNodeHandlers(
        string $conn,
        int $systemId,
        int $instanceId,
        string $currentNodeId,
    ): array {
        $run = DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', '!=', $currentNodeId)
            ->where('node_type', 'approval')
            ->where('status', 'approved')
            ->whereNotNull('ended_at')
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->first();

        if ($run === null) {
            return [];
        }

        $query = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', (string) $run->node_id)
            ->where('task_type', 'approve')
            ->where('status', 'done')
            // 系统给的同意照样算「经他手」：连着几级都是同一个人时，链条不能在中间断掉
            ->whereIn('action', ['approve', self::ACTION_AUTO_APPROVE]);

        // 退回后重进过的节点会留着上一轮的已办，按本轮开始时间划一刀
        if (($run->started_at ?? null) !== null) {
            $query->where('completed_at', '>=', $run->started_at);
        }

        return $query->pluck('assignee_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 处理同意/拒绝/退回；返回实例最新状态摘要。
     *
     * @param  string|null  $targetNodeId  退回目标节点；发起人用 TARGET_INITIATOR
     * @param  string|null  $resumeMode  节点配了「由退回操作人选择」时，操作人当场选的重提走向
     * @return array{instance_status: string, node_status: ?string}
     */
    public function handleTaskAction(
        string $conn,
        int $systemId,
        object $task,
        object $instance,
        int $actorId,
        string $action,
        ?string $comment,
        ?string $targetNodeId = null,
        ?string $resumeMode = null,
    ): array {
        if ((string) ($task->task_type ?? 'approve') !== 'approve') {
            throw new \InvalidArgumentException('cc tasks cannot be acted on');
        }
        if ((string) $task->status !== 'pending') {
            throw new \InvalidArgumentException('task is not pending');
        }
        if ((int) $task->assignee_id !== $actorId) {
            throw new \InvalidArgumentException('only assignee can act on this task');
        }
        if (! in_array($action, ['approve', 'reject', 'rollback'], true)) {
            throw new \InvalidArgumentException('unsupported action: '.$action);
        }
        if ((string) $instance->status !== 'running') {
            throw new \InvalidArgumentException('instance is not running');
        }

        // 前加签期间宿主任务冻结：加签人还没给意见，发起加签的人先不能表态
        if ($this->openChildren($conn, $systemId, (int) $task->id, 'before') > 0) {
            throw new \InvalidArgumentException('已加签，请等加签人处理完再操作');
        }
        // 加签人是临时插进来的一环，只对本次审批表态，不参与节点级的流程调度
        if ($this->isAddSignTask($task) && ! in_array($action, ['approve', 'reject'], true)) {
            throw new \InvalidArgumentException('加签人只能同意或拒绝');
        }

        // 检查节点按钮是否启用
        $node = FlowTreeNavigator::findNode(
            $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [],
            (string) $task->node_id
        );
        if ($node && ! $this->isButtonEnabled($node, $action)) {
            throw new \InvalidArgumentException("button '{$action}' is disabled on this node");
        }

        // 退回的目标与重提走向要在改动任何数据之前定下来：校验不过就整个动作不成立
        $rollback = null;
        if ($action === 'rollback') {
            if (! is_array($node)) {
                throw new \InvalidArgumentException('node not found in flow snapshot: '.$task->node_id);
            }
            $rollback = $this->prepareRollback(
                $conn,
                $systemId,
                $instance,
                $node,
                (string) $task->node_id,
                $targetNodeId,
                $resumeMode,
                $comment
            );
        }

        $strategy = $this->strategyOf(
            $this->nodeRun($conn, $systemId, (int) $instance->id, (string) $task->node_id),
            is_array($node) ? $node : null
        );

        // 依次审批：只能处理当前最小 seq 的 pending（仅审批任务）
        if ($strategy === 'order') {
            $minSeq = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                ->where('instance_id', (int) $instance->id)
                ->where('node_id', (string) $task->node_id)
                ->where('task_type', 'approve')
                ->where('status', 'pending')
                ->min('seq');
            if ((int) $task->seq !== (int) $minSeq) {
                throw new \InvalidArgumentException('依次审批：请等前一位审批人处理完');
            }
        }

        DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('id', (int) $task->id)
            ->update([
                'status' => 'done',
                'action' => $action,
                'comment' => $comment,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

        $this->logAction(
            $conn,
            $systemId,
            (int) $instance->id,
            (int) $task->id,
            $actorId,
            $action,
            (string) $task->node_id,
            $rollback['target'] ?? null,
            $rollback === null
                ? ['comment' => $comment]
                : ['comment' => $comment, 'resume_mode' => $rollback['resume_mode']]
        );

        if ($rollback !== null) {
            return $this->applyRollback($conn, $systemId, $instance, (string) $task->node_id, $rollback);
        }

        if ($action === 'reject') {
            // 前加签本质是咨询：请人先看一眼再由我拍板。被咨询的人说「不行」，
            // 应该把球还给发起加签的人由他决定，而不是替他把整条流程毙掉。
            // 后加签和会签的新增负责人是正式审批环节，拒绝就是拒绝，照常终止。
            if ((string) ($task->sign_mode ?? '') === 'before') {
                return ['instance_status' => 'running', 'node_status' => 'active'];
            }

            // 取消同节点其余审批任务，含还没激活的后加签（不影响抄送）
            DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                ->where('instance_id', (int) $instance->id)
                ->where('node_id', (string) $task->node_id)
                ->where('task_type', 'approve')
                ->whereIn('status', self::OPEN_STATUSES)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);

            $this->completeNodeRun($conn, $systemId, (int) $instance->id, (string) $task->node_id, 'rejected', 'reject');
            $this->finishInstance($conn, $systemId, (int) $instance->id, 'rejected', $comment);

            return ['instance_status' => 'rejected', 'node_status' => 'rejected'];
        }

        // 前加签人同意，只是把球还给发起加签的人（他的任务一直挂着，此刻自动解冻）。
        // 这一环不产生节点级结论，尤其在或签下不能顺势判定节点通过。
        if ((string) ($task->sign_mode ?? '') === 'before') {
            return ['instance_status' => 'running', 'node_status' => 'active'];
        }

        // 后加签的人此刻才轮到：这就是「加签期间冻结节点」的落点。
        // 依次审批下，节点不推进 → 后面那位的待办不会被建出来，冻结自然成立
        if ($this->activateQueuedAddSigns($conn, $systemId, (int) $instance->id, (int) $task->id) > 0) {
            return ['instance_status' => 'running', 'node_status' => 'active'];
        }

        // approve 汇聚（仅审批任务）
        $pendingLeft = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', (int) $instance->id)
            ->where('node_id', (string) $task->node_id)
            ->where('task_type', 'approve')
            ->where('status', 'pending')
            ->count();

        // 本节点还有加签没了结（别人挂着的、或还没激活的），节点一律不推进，
        // 否则那些加签任务会变成指向已完结节点的孤儿待办
        if ($this->hasOpenAddSign($conn, $systemId, (int) $instance->id, (string) $task->node_id)) {
            return ['instance_status' => 'running', 'node_status' => 'active'];
        }

        $nodePassed = false;
        if ($strategy === 'any') {
            $nodePassed = true;
            DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                ->where('instance_id', (int) $instance->id)
                ->where('node_id', (string) $task->node_id)
                ->where('task_type', 'approve')
                ->whereIn('status', self::OPEN_STATUSES)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
        } elseif ($strategy === 'order') {
            // 轮到下一位就把他的待办建出来，节点接着等；没有下一位才算这一节通过。
            // pendingLeft 不为 0 说明这个节点是老数据（当年一次性把人全建齐了），
            // 那就沿用原来的判据，别再多建一条。
            if ($pendingLeft === 0 && $this->activateNextOrderApprover($conn, $systemId, $instance, $task)) {
                return ['instance_status' => 'running', 'node_status' => 'active'];
            }
            $nodePassed = $pendingLeft === 0;
        } elseif ($strategy === 'all') {
            $nodePassed = $pendingLeft === 0;
        }

        if (! $nodePassed) {
            return ['instance_status' => 'running', 'node_status' => 'active'];
        }

        $this->completeNodeRun($conn, $systemId, (int) $instance->id, (string) $task->node_id, 'approved', 'approve');
        $fresh = $this->reloadInstance($conn, $systemId, (int) $instance->id);
        $result = $this->continueAfterNode($conn, $systemId, $fresh, (string) $task->node_id);
        $fresh = $this->reloadInstance($conn, $systemId, (int) $instance->id);

        return [
            'instance_status' => (string) $fresh->status,
            'node_status' => $result === 'waiting' ? 'approved' : (string) $fresh->status,
        ];
    }

    private function isButtonEnabled(array $node, string $action): bool
    {
        return $this->rollbackPolicy->isButtonEnabled($node, $action);
    }

    /**
     * 当前节点可退回到哪些目标。
     *
     * 候选只从「这张单子实际跑过且已通过」的审批节点里取，不是在流程树上算上游：
     * 有条件分支时静态上游集合会包含压根没走到的分支，退过去流程就跑飞了。
     *
     * @return list<array{node_id: string, node_name: string}>
     */
    public function rollbackTargets(string $conn, int $systemId, object $instance, string $currentNodeId): array
    {
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $node = FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], $currentNodeId);
        if (! is_array($node)) {
            return [];
        }

        $passed = DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
            ->where('instance_id', (int) $instance->id)
            ->where('node_type', 'approval')
            ->where('status', 'approved')
            ->where('node_id', '!=', $currentNodeId)
            ->orderBy('id')
            ->get()
            ->map(static fn ($r): array => [
                'node_id' => (string) $r->node_id,
                'node_name' => (string) ($r->node_name ?? ''),
            ])
            ->all();

        return $this->rollbackPolicy->selectTargets($node, $passed);
    }

    /**
     * 退回前的校验：目标必须在候选内，重提走向必须定得下来。
     *
     * @param  array<string, mixed>  $node
     * @return array{target: string, resume_mode: string}
     */
    private function prepareRollback(
        string $conn,
        int $systemId,
        object $instance,
        array $node,
        string $currentNodeId,
        ?string $targetNodeId,
        ?string $resumeMode,
        ?string $comment,
    ): array {
        if ($this->rollbackPolicy->configOf($node)['commentRequired'] && trim((string) $comment) === '') {
            throw new \InvalidArgumentException('rollback comment is required');
        }

        $targets = $this->rollbackTargets($conn, $systemId, $instance, $currentNodeId);
        if ($targets === []) {
            throw new \InvalidArgumentException('no rollback target available');
        }

        $target = trim((string) $targetNodeId);
        if ($target === '') {
            if (count($targets) > 1) {
                throw new \InvalidArgumentException('target_node_id is required');
            }
            $target = $targets[0]['node_id'];
        }
        if (! in_array($target, array_column($targets, 'node_id'), true)) {
            throw new \InvalidArgumentException('rollback target is not allowed: '.$target);
        }

        return [
            'target' => $target,
            'resume_mode' => $this->rollbackPolicy->resolveResumeMode($node, $target, $resumeMode),
        ];
    }

    /**
     * @param  array{target: string, resume_mode: string}  $rollback
     * @return array{instance_status: string, node_status: ?string}
     */
    private function applyRollback(
        string $conn,
        int $systemId,
        object $instance,
        string $fromNodeId,
        array $rollback,
    ): array {
        $instanceId = (int) $instance->id;

        // 同节点其余待审批作废：单子已经退走了，留着会让别人对着空流程操作。
        // 还没激活的后加签任务一并作废，否则它会永远等一个不会再来的激活时机
        DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $fromNodeId)
            ->where('task_type', 'approve')
            ->whereIn('status', self::OPEN_STATUSES)
            ->update(['status' => 'cancelled', 'updated_at' => now()]);

        $this->completeNodeRun($conn, $systemId, $instanceId, $fromNodeId, 'returned', 'rollback');

        if ($rollback['target'] === self::TARGET_INITIATOR) {
            return $this->returnToInitiator($conn, $systemId, $instance, $fromNodeId, $rollback['resume_mode']);
        }

        $this->reenterNode(
            $conn,
            $systemId,
            $this->reloadInstance($conn, $systemId, $instanceId),
            $rollback['target']
        );
        $fresh = $this->reloadInstance($conn, $systemId, $instanceId);

        return ['instance_status' => (string) $fresh->status, 'node_status' => 'returned'];
    }

    /**
     * 退回给发起人：流程不结束，改由发起人持有，并给他建一条重新提交待办。
     *
     * @return array{instance_status: string, node_status: ?string}
     */
    private function returnToInitiator(
        string $conn,
        int $systemId,
        object $instance,
        string $fromNodeId,
        string $resumeMode,
    ): array {
        $instanceId = (int) $instance->id;

        DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->where('id', $instanceId)
            ->update([
                'status' => 'returned',
                'current_node_id' => null,
                'current_path' => null,
                'resume_mode' => $resumeMode,
                // 「从当前节点审批」要记住是从哪个节点退回的，重新提交时直接回到那里
                'resume_node_id' => $resumeMode === 'current' ? $fromNodeId : null,
                'updated_at' => now(),
            ]);

        DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))->insert([
            'instance_id' => $instanceId,
            'node_id' => self::TARGET_INITIATOR,
            'node_name' => '重新提交',
            'assignee_id' => (int) $instance->initiator_id,
            'task_type' => 'resubmit',
            'status' => 'pending',
            'seq' => 1,
            'source' => self::SOURCE_ROLLBACK,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['instance_status' => 'returned', 'node_status' => 'returned'];
    }

    /**
     * 发起人改完数据重新提交，流程继续。
     *
     * @return array{instance_status: string, node_status: ?string}
     */
    public function resubmit(string $conn, int $systemId, object $instance, int $actorId): array
    {
        if ((string) $instance->status !== 'returned') {
            throw new \InvalidArgumentException('instance is not returned');
        }
        if ((int) $instance->initiator_id !== $actorId) {
            throw new \InvalidArgumentException('only initiator can resubmit');
        }

        $instanceId = (int) $instance->id;
        $resumeMode = (string) ($instance->resume_mode ?? 'restart');
        $resumeNodeId = $instance->resume_node_id !== null ? (string) $instance->resume_node_id : '';

        DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('task_type', 'resubmit')
            ->where('status', 'pending')
            ->update([
                'status' => 'done',
                'action' => 'resubmit',
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

        DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->where('id', $instanceId)
            ->update([
                'status' => 'running',
                'resume_mode' => null,
                'resume_node_id' => null,
                'updated_at' => now(),
            ]);

        $this->logAction(
            $conn,
            $systemId,
            $instanceId,
            null,
            $actorId,
            'resubmit',
            null,
            $resumeMode === 'current' ? $resumeNodeId : null,
            ['resume_mode' => $resumeMode]
        );

        $fresh = $this->reloadInstance($conn, $systemId, $instanceId);

        // 「从当前节点审批」直接跳回退回发生的那个节点，中途的条件节点不再求值——
        // 这是该模式的既定语义：数据改动若影响分支走向，也沿用退回时那次的路由结果。
        // 目标节点定位不到（快照异常）时降级成从头走，不能把单子卡死。
        $result = $resumeMode === 'current' && $resumeNodeId !== ''
            ? $this->reenterNodeOrRestart($conn, $systemId, $fresh, $resumeNodeId)
            : $this->advanceMain($conn, $systemId, $fresh, 0);

        $fresh = $this->reloadInstance($conn, $systemId, $instanceId);

        return [
            'instance_status' => (string) $fresh->status,
            'node_status' => $result === 'waiting' ? 'active' : (string) $fresh->status,
        ];
    }

    /**
     * 该节点配置的转交候选人（已规范为平台 user_id）。
     *
     * 复用审批人那套解析：设计器存的成员结构里 user_id / iam_user_id 混过，
     * 自己再解析一遍迟早和审批人对不上号。
     *
     * @return list<int>
     */
    public function transferCandidates(string $conn, int $systemId, object $instance, string $nodeId): array
    {
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $node = FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], $nodeId);
        if (! is_array($node)) {
            return [];
        }

        $raw = $this->transferPolicy->rawCandidates($node);
        if ($raw === []) {
            return [];
        }

        return $this->approvers->resolve(
            ['mode' => 'member', 'members' => $raw],
            (int) $instance->initiator_id,
            ApprovalFormValues::fromInstance($instance),
            $conn
        );
    }

    /**
     * 转交弹框该列出的人：候选名单里去掉操作人自己，以及本节点已经排上队的人。
     *
     * 和 transfer() 的校验共用 nodeQueuedAssignees，列表里就不会出现点了才报错的人。
     *
     * @return list<int>
     */
    public function transferCandidatesFor(
        string $conn,
        int $systemId,
        object $instance,
        string $nodeId,
        int $actorId
    ): array {
        $all = $this->transferCandidates($conn, $systemId, $instance, $nodeId);
        if ($all === []) {
            return [];
        }

        $instanceId = (int) $instance->id;
        $mine = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->where('task_type', 'approve')
            ->where('status', 'pending')
            ->where('assignee_id', $actorId)
            ->first();
        if ($mine === null) {
            return [];
        }

        $blocked = $this->nodeQueuedAssignees($conn, $systemId, $instanceId, $nodeId, (int) $mine->id, (int) $mine->seq);
        $blocked[] = $actorId;

        return array_values(array_filter($all, static fn (int $uid): bool => ! in_array($uid, $blocked, true)));
    }

    /**
     * 本节点上已经排上队的审批人：在办与待激活任务的处理人，加上依次审批下还没建待办的后续几位。
     *
     * 转交、加签都要避开这些人，否则同一个节点上会出现重复审批。有两类人光查在办任务看不到：
     * 依次审批只建当前那一条待办，后面的人在名册里；后加签的人则挂在 queued 上等激活。
     *
     * @return list<int>
     */
    private function nodeQueuedAssignees(
        string $conn,
        int $systemId,
        int $instanceId,
        string $nodeId,
        int $actorTaskId,
        int $actorSeq
    ): array {
        $ids = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->where('task_type', 'approve')
            ->whereIn('status', self::OPEN_STATUSES)
            ->where('id', '!=', $actorTaskId)
            ->pluck('assignee_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $run = $this->nodeRun($conn, $systemId, $instanceId, $nodeId);
        if ((string) ($run->strategy ?? '') === 'order') {
            foreach (array_slice($this->rosterOf($run), $actorSeq) as $uid) {
                $ids[] = (int) $uid;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * 转交：同一节点内换人，流程进度不动。
     *
     * 不走 handleTaskAction 的汇聚分支——那套逻辑会把「任务变成 done」理解成有人处理完了，
     * 或签下会直接判定节点通过。转交没有产生任何审批结论，只是任务换了个人拿着。
     *
     * 原任务标记为 done/transfer 而不是就地改 assignee_id：改归属的话，转出人的已办里
     * 什么都不剩，轨迹上也看不出这一环是怎么换的人。
     *
     * @return array{instance_status: string, node_status: ?string}
     */
    public function transfer(
        string $conn,
        int $systemId,
        object $task,
        object $instance,
        int $actorId,
        int $assigneeId,
        ?string $comment,
    ): array {
        if ((string) ($task->task_type ?? 'approve') !== 'approve') {
            throw new \InvalidArgumentException('cc tasks cannot be acted on');
        }
        if ((string) $task->status !== 'pending') {
            throw new \InvalidArgumentException('task is not pending');
        }
        if ((int) $task->assignee_id !== $actorId) {
            throw new \InvalidArgumentException('only assignee can act on this task');
        }
        if ((string) $instance->status !== 'running') {
            throw new \InvalidArgumentException('instance is not running');
        }

        $nodeId = (string) $task->node_id;
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $node = FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], $nodeId);
        if (! is_array($node) || ! $this->isButtonEnabled($node, 'transfer')) {
            throw new \InvalidArgumentException("button 'transfer' is disabled on this node");
        }

        if ($this->isAddSignTask($task)) {
            throw new \InvalidArgumentException('加签人只能同意或拒绝');
        }
        // 加签是「我请这个人来看一眼」，责任落在发起加签的人身上。带着未了结的加签转交，
        // 受让人会莫名接手一段自己没发起的委托关系，轨迹上也读不出这是谁请的人
        if ($this->openChildren($conn, $systemId, (int) $task->id) > 0) {
            throw new \InvalidArgumentException('已加签，请等加签处理完再转交');
        }

        $instanceId = (int) $instance->id;
        $tasks = ApprovalRuntimeSchema::tasksTable($systemId);

        $this->transferPolicy->assertAssignable(
            $this->transferCandidates($conn, $systemId, $instance, $nodeId),
            $assigneeId,
            $actorId,
            $this->nodeQueuedAssignees($conn, $systemId, $instanceId, $nodeId, (int) $task->id, (int) $task->seq)
        );

        DB::connection($conn)->table($tasks)
            ->where('id', (int) $task->id)
            ->update([
                'status' => 'done',
                'action' => 'transfer',
                'comment' => $comment,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

        // 沿用原来的 seq：依次审批下换人不该改变他在队列里的位置
        DB::connection($conn)->table($tasks)->insert([
            'instance_id' => $instanceId,
            'node_id' => $nodeId,
            'node_name' => $task->node_name,
            'assignee_id' => $assigneeId,
            'task_type' => 'approve',
            'status' => 'pending',
            'seq' => (int) $task->seq,
            'source' => self::SOURCE_TRANSFER,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->replaceNodeRunAssignee($conn, $systemId, $instanceId, $nodeId, (int) $task->seq, $assigneeId);

        $this->logAction($conn, $systemId, $instanceId, (int) $task->id, $actorId, 'transfer', $nodeId, null, [
            'comment' => $comment,
            'to_user_id' => $assigneeId,
        ]);

        return ['instance_status' => 'running', 'node_status' => 'active'];
    }

    /**
     * 加签候选人；节点没开加签或没圈人时为空。
     *
     * @return list<int>
     */
    public function addSignCandidates(string $conn, int $systemId, object $instance, string $nodeId): array
    {
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $node = FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], $nodeId);
        if (! is_array($node)) {
            return [];
        }

        $raw = $this->addSignPolicy->rawCandidates($node);
        if ($raw === []) {
            return [];
        }

        return $this->approvers->resolve(
            ['mode' => 'member', 'members' => $raw],
            (int) $instance->initiator_id,
            ApprovalFormValues::fromInstance($instance),
            $conn
        );
    }

    /**
     * 加签弹框该给出的选项：候选人去掉本节点已经排上队的人，方式按节点策略给。
     *
     * 候选人为空、或操作人手上这条任务本身就是加签来的，都返回空候选，前端据此不出按钮。
     *
     * @return array{candidates: list<int>, modes: list<string>}
     */
    public function addSignOptionsFor(
        string $conn,
        int $systemId,
        object $instance,
        string $nodeId,
        int $actorId
    ): array {
        $empty = ['candidates' => [], 'modes' => []];

        $all = $this->addSignCandidates($conn, $systemId, $instance, $nodeId);
        if ($all === []) {
            return $empty;
        }

        $instanceId = (int) $instance->id;
        $mine = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->where('task_type', 'approve')
            ->where('status', 'pending')
            ->where('assignee_id', $actorId)
            ->first();
        if ($mine === null || $this->isAddSignTask($mine)) {
            return $empty;
        }

        $blocked = $this->nodeQueuedAssignees($conn, $systemId, $instanceId, $nodeId, (int) $mine->id, (int) $mine->seq);
        $blocked[] = $actorId;

        $run = $this->nodeRun($conn, $systemId, $instanceId, $nodeId);

        return [
            'candidates' => array_values(array_filter(
                $all,
                static fn (int $uid): bool => ! in_array($uid, $blocked, true)
            )),
            'modes' => $this->addSignPolicy->modesFor(
                $this->strategyOf($run, null),
                count($this->rosterOf($run))
            ),
        ];
    }

    /**
     * 加签：在本节点临时插入审批人，流程进度不动。
     *
     * 和转交一样不走 handleTaskAction 的汇聚——加签本身没有产生任何审批结论，
     * 发起加签的人手上那条待办依旧挂着。
     *
     * 前加签的人立刻收到待办，同时宿主被冻结（见 handleTaskAction 开头）；
     * 后加签的人先落成 queued，等宿主同意后才激活。后者是「依次审批冻结」的关键：
     * 节点没推进，下一位的待办就不会被建出来，不需要另设一套冻结开关。
     *
     * @param  list<int>  $assigneeIds
     * @return array{instance_status: string, node_status: ?string}
     */
    public function addSign(
        string $conn,
        int $systemId,
        object $task,
        object $instance,
        int $actorId,
        array $assigneeIds,
        string $mode,
        ?string $comment,
    ): array {
        if ((string) ($task->task_type ?? 'approve') !== 'approve') {
            throw new \InvalidArgumentException('cc tasks cannot be acted on');
        }
        if ((string) $task->status !== 'pending') {
            throw new \InvalidArgumentException('task is not pending');
        }
        if ((int) $task->assignee_id !== $actorId) {
            throw new \InvalidArgumentException('only assignee can act on this task');
        }
        if ((string) $instance->status !== 'running') {
            throw new \InvalidArgumentException('instance is not running');
        }

        $nodeId = (string) $task->node_id;
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $node = FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], $nodeId);
        if (! is_array($node) || ! $this->isButtonEnabled($node, 'addSign')) {
            throw new \InvalidArgumentException("button 'addSign' is disabled on this node");
        }

        $instanceId = (int) $instance->id;
        $tasks = ApprovalRuntimeSchema::tasksTable($systemId);

        $this->addSignPolicy->assertCanAddSign(
            isset($task->sign_mode) ? (string) $task->sign_mode : null,
            $this->openChildren($conn, $systemId, (int) $task->id)
        );

        $run = $this->nodeRun($conn, $systemId, $instanceId, $nodeId);
        $strategy = $this->strategyOf($run, $node);
        $resolved = $this->addSignPolicy->resolveMode($strategy, count($this->rosterOf($run)), $mode);

        $assigneeIds = array_values(array_map(static fn ($id): int => (int) $id, $assigneeIds));
        $this->addSignPolicy->assertAddable(
            $assigneeIds,
            $this->addSignCandidates($conn, $systemId, $instance, $nodeId),
            $actorId,
            $this->nodeQueuedAssignees($conn, $systemId, $instanceId, $nodeId, (int) $task->id, (int) $task->seq),
            $this->addedSoFar($conn, $systemId, $instanceId, $nodeId)
        );

        // 或签下加签即「这一单归我了」：留着别人的待办，他随手一批节点就过了，
        // 加签人的意见还没进来就成了废票。这里直接作废其余待办
        if ($strategy === 'any') {
            DB::connection($conn)->table($tasks)
                ->where('instance_id', $instanceId)
                ->where('node_id', $nodeId)
                ->where('task_type', 'approve')
                ->whereIn('status', self::OPEN_STATUSES)
                ->where('id', '!=', (int) $task->id)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
        }

        // 沿用宿主的 seq：加签人是插在宿主这一环里的，不占依次审批的新位次
        foreach ($assigneeIds as $uid) {
            DB::connection($conn)->table($tasks)->insert([
                'instance_id' => $instanceId,
                'node_id' => $nodeId,
                'node_name' => $task->node_name,
                'assignee_id' => $uid,
                'task_type' => 'approve',
                'status' => $resolved === 'after' ? 'queued' : 'pending',
                'seq' => (int) $task->seq,
                'parent_task_id' => (int) $task->id,
                'sign_mode' => $resolved,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->logAction($conn, $systemId, $instanceId, (int) $task->id, $actorId, 'addsign', $nodeId, null, [
            'comment' => $comment,
            'mode' => $resolved,
            'to_user_ids' => $assigneeIds,
        ]);

        return ['instance_status' => 'running', 'node_status' => 'active'];
    }

    /**
     * 宿主处理完之后，把挂在它名下的后加签任务放出来。
     *
     * @return int 激活了几条
     */
    private function activateQueuedAddSigns(string $conn, int $systemId, int $instanceId, int $hostTaskId): int
    {
        return DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('parent_task_id', $hostTaskId)
            ->where('sign_mode', 'after')
            ->where('status', 'queued')
            ->update(['status' => 'pending', 'updated_at' => now()]);
    }

    /** 本节点还有没有没了结的加签（在办的，或还没激活的） */
    private function hasOpenAddSign(string $conn, int $systemId, int $instanceId, string $nodeId): bool
    {
        return DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->whereNotNull('sign_mode')
            ->whereIn('status', self::OPEN_STATUSES)
            ->exists();
    }

    /** 挂在某条任务名下、还没了结的加签数；$mode 为空时不限方向 */
    private function openChildren(string $conn, int $systemId, int $hostTaskId, ?string $mode = null): int
    {
        $q = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('parent_task_id', $hostTaskId)
            ->whereNotNull('sign_mode')
            ->whereIn('status', self::OPEN_STATUSES);

        if ($mode !== null) {
            $q->where('sign_mode', $mode);
        }

        return $q->count();
    }

    /** 本节点累计加签进来多少人（含已处理完的，对应节点级人数上限） */
    private function addedSoFar(string $conn, int $systemId, int $instanceId, string $nodeId): int
    {
        return DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->whereNotNull('sign_mode')
            ->count();
    }

    private function isAddSignTask(object $task): bool
    {
        return isset($task->sign_mode) && (string) $task->sign_mode !== '';
    }

    /**
     * 节点的多人审批策略。
     *
     * node_run 上记的是进节点那一刻定下的，比快照里的配置更权威——中途换了流程版本时，
     * 在跑的实例应当沿用它进来时那套规则。node_run 缺失（异常数据）才回退读快照。
     *
     * @param  array<string, mixed>|null  $node  快照里的节点配置
     */
    private function strategyOf(?object $run, ?array $node): string
    {
        $strategy = (string) ($run->strategy ?? '');
        if ($strategy === '' && is_array($node['approver'] ?? null)) {
            $strategy = (string) ($node['approver']['strategy'] ?? '');
        }

        return in_array($strategy, ['all', 'any', 'order'], true) ? $strategy : 'all';
    }

    /**
     * 转交后把名册上对应位置的人换成受让人。
     *
     * 名册是进节点时定下的有序全量名单，依次审批靠它排队，所以只能按位置换人，
     * 不能拿在办任务重建——那样会把还没轮到的人（依次）或已经处理完的人（会签）抹掉。
     */
    private function replaceNodeRunAssignee(
        string $conn,
        int $systemId,
        int $instanceId,
        string $nodeId,
        int $seq,
        int $assigneeId
    ): void {
        $roster = $this->nodeRunRoster($conn, $systemId, $instanceId, $nodeId);
        $next = $this->orderPolicy->replaceAt($roster, $seq, $assigneeId);
        if ($next === null) {
            return;
        }

        DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->update([
                'assignee_ids' => json_encode($next, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
    }

    /**
     * 依次审批：把名册上的下一位的待办建出来。
     *
     * @return bool 建了返回 true（节点继续等），已经是最后一位返回 false（节点可以过了）
     */
    private function activateNextOrderApprover(string $conn, int $systemId, object $instance, object $task): bool
    {
        $instanceId = (int) $instance->id;
        $nodeId = (string) $task->node_id;

        $roster = $this->nodeRunRoster($conn, $systemId, $instanceId, $nodeId);

        // 自动通过按人判，名册后面的人也可能命中，轮到谁就地判一次。
        // 判据在本节点跑完之前不会变：initiator 是死的，adjacent 认的是上一个已通过的节点，
        // 而当前节点这会儿还没通过，不会把自己算进去。
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $node = FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], $nodeId);
        $autoTargets = is_array($node)
            ? $this->autoApproveTargets($conn, $systemId, $instance, $node, $roster)
            : [];

        return $this->fillOrderQueue(
            $conn, $systemId, $instanceId, $nodeId, $task->node_name, $roster, (int) $task->seq, $autoTargets
        );
    }

    private function nodeRun(string $conn, int $systemId, int $instanceId, string $nodeId): ?object
    {
        return DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->first();
    }

    /** @return list<mixed> 节点进入时定下的有序审批人名册 */
    private function nodeRunRoster(string $conn, int $systemId, int $instanceId, string $nodeId): array
    {
        return $this->rosterOf($this->nodeRun($conn, $systemId, $instanceId, $nodeId));
    }

    /** @return list<mixed> */
    private function rosterOf(?object $run): array
    {
        if ($run === null) {
            return [];
        }

        $roster = json_decode((string) ($run->assignee_ids ?? '[]'), true);

        return is_array($roster) ? array_values($roster) : [];
    }

    /**
     * 发起人撤回：整条实例作废，流程不再往下走。
     *
     * 和退回的区别在方向——退回是审批人把球打回上游、流程还活着；撤回是发起人把已经
     * 发出去的请求整个收回来。所以撤回要作废别人手上的待办，而已经处理过的记录一律保留，
     * 那是审计痕迹，不能替别人抹掉。
     *
     * @return array{instance_status: string}
     */
    public function revoke(string $conn, int $systemId, object $instance, int $actorId, ?string $comment): array
    {
        if ((int) $instance->initiator_id !== $actorId) {
            throw new \InvalidArgumentException('only initiator can revoke');
        }

        $status = (string) $instance->status;
        $rule = $this->revokePolicy->ruleOf($this->decodeJson($instance->flow_snapshot));
        $handled = $this->hasHandledAction($conn, $systemId, (int) $instance->id);

        if (! $this->revokePolicy->canRevoke($rule, $status, $handled)) {
            throw new \InvalidArgumentException($this->revokePolicy->rejectReason($rule, $status, $handled));
        }

        $instanceId = (int) $instance->id;

        // 停在半路的那个节点要收尾，否则它会一直挂在「审批中」
        if ($instance->current_node_id !== null && (string) $instance->current_node_id !== '') {
            $this->completeNodeRun($conn, $systemId, $instanceId, (string) $instance->current_node_id, 'cancelled', 'revoke');
        }

        $this->finishInstance($conn, $systemId, $instanceId, 'revoked', $comment);

        // 退回态下发起人手上还有一条重提待办，一并作废；finishInstance 只管审批任务
        DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('task_type', 'resubmit')
            ->where('status', 'pending')
            ->update(['status' => 'cancelled', 'updated_at' => now()]);

        $this->logAction($conn, $systemId, $instanceId, null, $actorId, 'revoke', null, null, [
            'comment' => $comment,
            'rule' => $rule,
        ]);

        return ['instance_status' => 'revoked'];
    }

    /**
     * 是否已经有审批人做出过处理动作（同意/拒绝/退回/转交都算）。
     *
     * 自动通过不算。撤回规则「有人处理前可撤」问的是有没有人真的看过这张单子，
     * 而自动通过恰恰意味着没人看——被系统自己的动作把撤回口堵死，说不过去。
     */
    private function hasHandledAction(string $conn, int $systemId, int $instanceId): bool
    {
        return DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('task_type', 'approve')
            ->where('status', 'done')
            ->where(function ($q): void {
                $q->whereNull('action')->orWhere('action', '!=', self::ACTION_AUTO_APPROVE);
            })
            ->exists();
    }

    /**
     * 发起人当前能不能撤回；详情接口据此决定要不要给出撤回入口。
     */
    public function canRevoke(string $conn, int $systemId, object $instance, int $viewerId): bool
    {
        if ((int) $instance->initiator_id !== $viewerId) {
            return false;
        }

        return $this->revokePolicy->canRevoke(
            $this->revokePolicy->ruleOf($this->decodeJson($instance->flow_snapshot)),
            (string) $instance->status,
            $this->hasHandledAction($conn, $systemId, (int) $instance->id)
        );
    }

    /**
     * @return 'waiting'|'approved'|'rejected'
     */
    private function reenterNodeOrRestart(string $conn, int $systemId, object $instance, string $nodeId): string
    {
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        if (FlowTreeNavigator::locate(is_array($nodes) ? $nodes : [], $nodeId) === null) {
            return $this->advanceMain($conn, $systemId, $instance, 0);
        }

        return $this->reenterNode($conn, $systemId, $instance, $nodeId, self::ENTRY_RESUME);
    }

    /**
     * 重新激活某个审批节点：重新解析审批人并建新一轮任务。
     *
     * 这一轮不套用自动审批。退回的意思就是「这一节得有人再看一遍」，若目标节点的审批人
     * 恰好命中自动通过，重进的瞬间就又批过去了，退回等于白点一次——操作人只会看到单子
     * 原样弹回自己手上。往前正常推进时才谈得上「他刚看过、不必再看」。
     *
     * 依次审批下只压住重进时的第一位；后面的位次由 activateNextOrderApprover 按常规判，
     * 退回针对的是这个节点当下要处理的人，不是把整份名册的规则都掀掉。同理，名册后面
     * 那几位的待办也不标退回来源——单子轮到他们只是正常排到了，不是谁打回给他们的。
     *
     * @return 'waiting'|'approved'|'rejected'
     */
    private function reenterNode(
        string $conn,
        int $systemId,
        object $instance,
        string $nodeId,
        string $entry = self::ENTRY_ROLLBACK,
    ): string {
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];
        $loc = FlowTreeNavigator::locate(is_array($nodes) ? $nodes : [], $nodeId);
        if ($loc === null) {
            throw new \InvalidArgumentException('rollback target not found in flow snapshot: '.$nodeId);
        }

        $node = $loc['chain'][$loc['index']] ?? null;
        if (! is_array($node)) {
            throw new \InvalidArgumentException('rollback target is not a valid node: '.$nodeId);
        }

        return $this->enterApprovalNode(
            $conn,
            $systemId,
            $instance,
            $node,
            ApprovalFormValues::fromInstance($instance),
            (int) $instance->initiator_id,
            $loc['parent_node_id'],
            $loc['branch_id'],
            $entry
        );
    }

    private function completeNodeRun(
        string $conn,
        int $systemId,
        int $instanceId,
        string $nodeId,
        string $status,
        string $resultAction,
    ): void {
        DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('node_id', $nodeId)
            ->update([
                'status' => $status,
                'result_action' => $resultAction,
                'ended_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function finishInstance(string $conn, int $systemId, int $instanceId, string $status, ?string $comment): void
    {
        DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->where('id', $instanceId)
            ->update([
                'status' => $status,
                'current_node_id' => null,
                'ended_at' => now(),
                'result_comment' => $comment,
                'updated_at' => now(),
            ]);

        // 取消全部剩余审批任务，含还没激活的后加签（抄送记录保留）
        DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('task_type', 'approve')
            ->whereIn('status', self::OPEN_STATUSES)
            ->update(['status' => 'cancelled', 'updated_at' => now()]);

        $this->logAction($conn, $systemId, $instanceId, null, 0, 'instance_'.$status, null, null, [
            'comment' => $comment,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upsertNodeRun(string $conn, int $systemId, int $instanceId, array $data): void
    {
        $table = ApprovalRuntimeSchema::nodeRunsTable($systemId);
        $existing = DB::connection($conn)->table($table)
            ->where('instance_id', $instanceId)
            ->where('node_id', $data['node_id'])
            ->first();

        $payload = [
            'node_type' => $data['node_type'],
            'node_name' => $data['node_name'] ?? null,
            'parent_node_id' => $data['parent_node_id'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'path' => isset($data['path']) ? json_encode($data['path'], JSON_UNESCAPED_UNICODE) : null,
            'status' => $data['status'],
            'assignee_ids' => isset($data['assignee_ids']) ? json_encode($data['assignee_ids'], JSON_UNESCAPED_UNICODE) : null,
            'strategy' => $data['strategy'] ?? null,
            'matched_branch_id' => $data['matched_branch_id'] ?? null,
            'match_detail' => isset($data['match_detail']) ? json_encode($data['match_detail'], JSON_UNESCAPED_UNICODE) : null,
            'result_action' => $data['result_action'] ?? null,
            'result_payload' => isset($data['result_payload']) ? json_encode($data['result_payload'], JSON_UNESCAPED_UNICODE) : null,
            'started_at' => $data['started_at'] ?? null,
            'ended_at' => $data['ended_at'] ?? null,
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::connection($conn)->table($table)->where('id', $existing->id)->update($payload);
        } else {
            DB::connection($conn)->table($table)->insert($payload + [
                'instance_id' => $instanceId,
                'node_id' => $data['node_id'],
                'created_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function logAction(
        string $conn,
        int $systemId,
        int $instanceId,
        ?int $taskId,
        int $actorId,
        string $action,
        ?string $fromNodeId,
        ?string $toNodeId,
        ?array $payload,
    ): void {
        DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))->insert([
            'instance_id' => $instanceId,
            'task_id' => $taskId,
            'actor_id' => $actorId,
            'action' => $action,
            'from_node_id' => $fromNodeId,
            'to_node_id' => $toNodeId,
            'payload' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => now(),
        ]);
    }

    private function reloadInstance(string $conn, int $systemId, int $id): object
    {
        $row = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))->where('id', $id)->first();
        if (! $row) {
            throw new \RuntimeException('approval instance not found: '.$id);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function decodeJson(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
