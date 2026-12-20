<?php

namespace Tests\Unit;

use App\Domain\Workflow\Runtime\ApprovalInitiatedRows;
use PHPUnit\Framework\TestCase;

/**
 * 「我发起的」批量取数后的归属：错了不会报错，只会让 A 单据显示 B 单据的审批人。
 */
class ApprovalInitiatedRowsTest extends TestCase
{
    public function test_assignees_are_grouped_under_their_own_instance(): void
    {
        $tasks = [
            self::row(['instance_id' => 7, 'assignee_id' => 101]),
            self::row(['instance_id' => 9, 'assignee_id' => 202]),
            self::row(['instance_id' => 7, 'assignee_id' => 102]),
        ];

        $this->assertSame(
            [7 => [101, 102], 9 => [202]],
            ApprovalInitiatedRows::assigneeIdsByInstance($tasks)
        );
    }

    public function test_instance_without_pending_task_is_absent_instead_of_empty(): void
    {
        // 调用方用 ?? [] 兜底，这里不必为没待办的实例占位
        $this->assertSame([], ApprovalInitiatedRows::assigneeIdsByInstance([]));
    }

    public function test_instances_not_sitting_on_a_node_are_skipped(): void
    {
        $instances = [
            self::row(['id' => 1, 'current_node_id' => 'approval_1']),
            self::row(['id' => 2, 'current_node_id' => null]),
            self::row(['id' => 3, 'current_node_id' => '']),
        ];

        $this->assertSame(
            [1 => 'approval_1'],
            ApprovalInitiatedRows::currentNodeIdByInstance($instances)
        );
    }

    public function test_only_the_run_of_the_current_node_supplies_the_name(): void
    {
        // 同一实例的历史节点会跟着 whereIn 一起被取回，不能拿它当「当前节点」
        $runs = [
            self::row(['instance_id' => 1, 'node_id' => 'approval_1', 'node_name' => '部门经理']),
            self::row(['instance_id' => 1, 'node_id' => 'approval_2', 'node_name' => '总经理']),
        ];

        $this->assertSame(
            [1 => '总经理'],
            ApprovalInitiatedRows::nodeNamesByInstance($runs, [1 => 'approval_2'])
        );
    }

    public function test_run_of_another_instance_never_leaks_across(): void
    {
        // 两个实例恰好都停在同名节点上，各自只能拿到自己那一行
        $runs = [
            self::row(['instance_id' => 1, 'node_id' => 'approval_1', 'node_name' => '一号单的经理']),
            self::row(['instance_id' => 2, 'node_id' => 'approval_1', 'node_name' => '二号单的经理']),
        ];

        $this->assertSame(
            [1 => '一号单的经理', 2 => '二号单的经理'],
            ApprovalInitiatedRows::nodeNamesByInstance($runs, [1 => 'approval_1', 2 => 'approval_1'])
        );
    }

    public function test_blank_node_name_falls_through_to_the_status_wording(): void
    {
        $runs = [self::row(['instance_id' => 1, 'node_id' => 'approval_1', 'node_name' => null])];

        $this->assertSame([], ApprovalInitiatedRows::nodeNamesByInstance($runs, [1 => 'approval_1']));
    }

    public function test_latest_instance_wins_for_a_resubmitted_form(): void
    {
        // 取回顺序不保证按 id，旧实例排在后面也不能把新实例换掉
        $instances = [
            self::row(['id' => 12, 'form_instance_id' => 'f-a', 'status' => 'running']),
            self::row(['id' => 5, 'form_instance_id' => 'f-a', 'status' => 'revoked']),
            self::row(['id' => 8, 'form_instance_id' => 'f-b', 'status' => 'approved']),
        ];

        $latest = ApprovalInitiatedRows::latestByForm($instances);

        $this->assertSame(['f-a', 'f-b'], array_keys($latest));
        $this->assertSame(12, $latest['f-a']->id);
        $this->assertSame(8, $latest['f-b']->id);
    }

    public function test_finished_instances_explain_why_they_have_no_current_node(): void
    {
        $this->assertSame('流程结束', ApprovalInitiatedRows::nodeNameByStatus('approved'));
        $this->assertSame('已拒绝', ApprovalInitiatedRows::nodeNameByStatus('rejected'));
        $this->assertSame('已退回，待重新提交', ApprovalInitiatedRows::nodeNameByStatus('returned'));
        $this->assertSame('已撤回', ApprovalInitiatedRows::nodeNameByStatus('revoked'));
    }

    public function test_in_flight_instances_have_no_fallback_wording(): void
    {
        $this->assertNull(ApprovalInitiatedRows::nodeNameByStatus('running'));
        $this->assertNull(ApprovalInitiatedRows::nodeNameByStatus('paused'));
        $this->assertNull(ApprovalInitiatedRows::nodeNameByStatus(''));
    }

    /** @param array<string, mixed> $attrs */
    private static function row(array $attrs): object
    {
        return (object) $attrs;
    }
}
