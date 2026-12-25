<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Domain\Workflow\Runtime\FlowTreeNavigator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置，product/47 第 3.1 节）：给 ApprovalRuntimeEngine 用的 trait（要用它的私有方法）。
 *
 * 告知确认 / 下发办理节点的「限时」和「提醒」：
 *   - 超时 remind：给还没处理的人记一次催办（流水 deadline_remind），只记一次；
 *   - 超时 autoPass：没处理的任务记成自动通过（意见「超时未确认，系统自动确认」），节点通过、流程继续；
 *   - 超时 escalate：没处理的任务取消，交给升级人（任务 source=escalate，流水 deadline_escalate），只升级一次；
 *   - 手动提醒：发起人点「提醒未处理的人」（流水 remind），10 分钟内一次。
 *
 * 平台还没有给审批待办发消息的通道，「提醒」落在流水上，待办列表按它标「已催办」。
 */
trait FlowKindEngine
{
    /** 手动提醒的最小间隔（秒） */
    private static int $jdy2RemindGap = 600;

    /**
     * 扫一个应用里所有在办的限时节点，到点的按配置处理。调用方负责 withTenant。
     *
     * @return array{checked: int, reminded: int, auto_passed: int, escalated: int}
     */
    public function jdy2SweepDeadlines(string $conn, int $systemId, ?Carbon $now = null, array $frozen = []): array
    {
        $now ??= now();
        $stats = ['checked' => 0, 'due' => 0, 'reminded' => 0, 'auto_passed' => 0, 'escalated' => 0];

        $runs = DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId).' as r')
            ->join(ApprovalRuntimeSchema::instancesTable($systemId).' as i', 'i.id', '=', 'r.instance_id')
            ->where('r.node_type', 'approval')
            ->where('r.status', 'active')
            ->where('i.status', 'running')
            ->whereNotNull('r.started_at')
            ->orderBy('r.id')
            ->limit(2000)
            ->get(['r.id', 'r.instance_id', 'r.node_id', 'r.started_at', 'i.flow_snapshot']);

        foreach ($runs as $candidate) {
            $stats['checked']++;
            // 先不加锁按快照判断：不是告知确认 / 下发办理、没设限时、还没到点的，直接跳过，不去锁老单据（复测问题 4）
            $peekNode = $this->jdy2NodeOf($candidate, (string) $candidate->node_id);
            $peek = FlowNodeKinds::deadlineOf($peekNode);
            if ($peek === null || Carbon::parse((string) $candidate->started_at)
                ->addMinutes((int) round($peek['hours'] * 60))->gt($now)) {
                continue;
            }
            $stats['due']++;
            $done = DB::connection($conn)->transaction(function () use ($conn, $systemId, $candidate, $now, $frozen): ?string {
                $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                    ->where('id', (int) $candidate->instance_id)->lockForUpdate()->first();
                if (! $instance || (string) $instance->status !== 'running') {
                    return null;
                }
                $run = $this->nodeRun($conn, $systemId, (int) $instance->id, (string) $candidate->node_id);
                if (! $run || (string) $run->status !== 'active' || $run->started_at === null) {
                    return null;
                }
                $node = $this->jdy2NodeOf($instance, (string) $run->node_id);
                $deadline = FlowNodeKinds::deadlineOf($node);
                if ($deadline === null) {
                    return null;
                }
                $startedAt = Carbon::parse((string) $run->started_at);
                $startedAt = $startedAt->addSeconds(\App\Support\Jdy2\SystemState::closedSeconds($conn, $systemId, $startedAt, $now)); // jdy2-close: deadline —— 系统关着的时间不算进限时
                $startedAt = $startedAt->copy()->addSeconds(\App\Release\CompanyFrozen::seconds($frozen, $startedAt->getTimestamp(), $now->getTimestamp())); // jdy2-freeze: deadline —— 停用的时间不算进限时
                if ($startedAt->copy()->addMinutes((int) round($deadline['hours'] * 60))->gt($now)) {
                    return null;
                }

                return $this->jdy2HandleTimeout($conn, $systemId, $instance, $node, $run, $deadline);
            });
            if ($done === FlowNodeKinds::TIMEOUT_REMIND) {
                $stats['reminded']++;
            } elseif ($done === FlowNodeKinds::TIMEOUT_AUTO_PASS) {
                $stats['auto_passed']++;
            } elseif ($done === FlowNodeKinds::TIMEOUT_ESCALATE) {
                $stats['escalated']++;
            }
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array{hours: float, on_timeout: string, escalate_members: list<mixed>}  $deadline
     * @return ?string 实际做了哪种处理；什么都没做（已处理过、没有待办）为 null
     */
    private function jdy2HandleTimeout(string $conn, int $systemId, object $instance, array $node, object $run, array $deadline): ?string
    {
        $instanceId = (int) $instance->id;
        $nodeId = (string) $run->node_id;
        $open = $this->openApproveTasks($conn, $systemId, $instanceId, $nodeId)->orderBy('id')->get();
        if ($open->isEmpty()) {
            return null;
        }

        $mode = $deadline['on_timeout'];
        if ($mode === FlowNodeKinds::TIMEOUT_ESCALATE) {
            $to = $this->approvers->resolve(
                ['mode' => 'member', 'members' => $deadline['escalate_members']],
                (int) $instance->initiator_id,
                \App\Domain\Workflow\Runtime\ApprovalFormValues::fromInstance($instance),
                $conn
            );
            // 升级人一个都解析不出来（离职了）就退一步只提醒，不能把单子交给空气
            $mode = $to === [] ? FlowNodeKinds::TIMEOUT_REMIND : $mode;
        }

        if ($mode === FlowNodeKinds::TIMEOUT_AUTO_PASS) {
            foreach ($open as $task) {
                DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('id', (int) $task->id)
                    ->update([
                        'status' => 'done',
                        'action' => self::ACTION_AUTO_APPROVE,
                        'comment' => '超时未处理，系统自动确认',
                        'completed_at' => now(),
                        'updated_at' => now(),
                    ]);
                $this->logAction($conn, $systemId, $instanceId, (int) $task->id, (int) $task->assignee_id,
                    self::ACTION_AUTO_APPROVE, $nodeId, null, ['reason' => 'deadline']);
            }
            $this->completeNodeRun($conn, $systemId, $instanceId, $nodeId, 'approved', 'approve');
            $this->continueAfterNode($conn, $systemId, $this->reloadInstance($conn, $systemId, $instanceId), $nodeId);

            return FlowNodeKinds::TIMEOUT_AUTO_PASS;
        }

        // 提醒、升级都只做一次：本轮节点开始以后做过就不再做
        $marker = $mode === FlowNodeKinds::TIMEOUT_ESCALATE ? 'deadline_escalate' : 'deadline_remind';
        $handled = DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('from_node_id', $nodeId)
            ->where('action', $marker)
            ->where('created_at', '>=', $run->started_at)
            ->exists();
        if ($handled) {
            return null;
        }

        $from = $open->pluck('assignee_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();

        if ($mode === FlowNodeKinds::TIMEOUT_ESCALATE) {
            $this->openApproveTasks($conn, $systemId, $instanceId, $nodeId)
                ->update(['status' => 'cancelled', 'comment' => '超时未处理，已升级', 'updated_at' => now()]);
            $roster = $this->rosterOf($run);
            // 升级人的序号排在名册之后：依次处理时他办完不会再去激活名册里剩下的人
            $seq = count($roster) + 1;
            foreach ($to as $uid) {
                DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))->insert([
                    'instance_id' => $instanceId,
                    'node_id' => $nodeId,
                    'node_name' => $run->node_name,
                    'assignee_id' => (int) $uid,
                    'task_type' => 'approve',
                    'status' => 'pending',
                    'seq' => $seq++,
                    'source' => 'escalate',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
                ->where('id', (int) $run->id)
                ->update([
                    'assignee_ids' => json_encode(array_values(array_unique(array_merge(
                        array_map('intval', array_filter($roster, 'is_numeric')), $to
                    ))), JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
            $this->logAction($conn, $systemId, $instanceId, null, 0, 'deadline_escalate', $nodeId, null, [
                'from' => $from,
                'to' => array_values($to),
            ]);

            return FlowNodeKinds::TIMEOUT_ESCALATE;
        }

        $this->logAction($conn, $systemId, $instanceId, null, 0, 'deadline_remind', $nodeId, null, ['user_ids' => $from]);

        return FlowNodeKinds::TIMEOUT_REMIND;
    }

    /**
     * 发起人手动提醒还没处理的人。
     *
     * @return array{reminded: list<int>, node_id: ?string}
     */
    public function jdy2Remind(string $conn, int $systemId, object $instance, int $actorId): array
    {
        if ((int) $instance->initiator_id !== $actorId) {
            throw new \InvalidArgumentException('只有发起人能提醒');
        }
        if ((string) $instance->status !== 'running') {
            throw new \InvalidArgumentException('这张单子已经不在流转中，不用提醒');
        }
        $instanceId = (int) $instance->id;

        $last = DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('action', 'remind')
            ->max('created_at');
        if ($last !== null && Carbon::parse((string) $last)->addSeconds(self::$jdy2RemindGap)->gt(now())) {
            throw new \InvalidArgumentException('刚提醒过，10 分钟后再试');
        }

        $open = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('task_type', 'approve')
            ->where('status', 'pending')
            ->orderBy('id')
            ->get(['assignee_id', 'node_id']);
        if ($open->isEmpty()) {
            throw new \InvalidArgumentException('现在没有人在等着处理');
        }

        $ids = $open->pluck('assignee_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        $nodeId = (string) $open->first()->node_id;
        $this->logAction($conn, $systemId, $instanceId, null, $actorId, 'remind', $nodeId, null, ['user_ids' => $ids]);

        return ['reminded' => $ids, 'node_id' => $nodeId];
    }

    /** @return ?array<string, mixed> */
    private function jdy2NodeOf(object $instance, string $nodeId): ?array
    {
        $nodes = $this->decodeJson($instance->flow_snapshot)['nodes'] ?? [];

        return FlowTreeNavigator::findNode(is_array($nodes) ? $nodes : [], $nodeId);
    }
}
