<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalTransferPolicy;
use Tests\TestCase;

/**
 * 转交策略：候选人怎么读、什么样的受让人不放行。
 */
class ApprovalTransferPolicyTest extends TestCase
{
    private ApprovalTransferPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ApprovalTransferPolicy;
    }

    public function test_old_snapshot_without_transfer_button_has_no_candidates(): void
    {
        // 老流程快照里没有 transfer 这一项，不能凭空给审批人多出一个转交入口
        $this->assertSame([], $this->policy->rawCandidates(['buttons' => [
            ['key' => 'approve', 'enabled' => true],
        ]]));
    }

    public function test_disabled_button_has_no_candidates(): void
    {
        // 配过人但按钮关掉了，等于这个节点不给转交
        $this->assertSame([], $this->policy->rawCandidates(['buttons' => [
            ['key' => 'transfer', 'enabled' => false, 'candidates' => [['user_id' => 7]]],
        ]]));
    }

    public function test_reads_candidates_from_enabled_button(): void
    {
        $node = ['buttons' => [
            ['key' => 'transfer', 'enabled' => true, 'candidates' => [['user_id' => 7], ['user_id' => 9]]],
        ]];

        $this->assertSame([['user_id' => 7], ['user_id' => 9]], $this->policy->rawCandidates($node));
    }

    public function test_enabled_button_without_candidates_is_empty(): void
    {
        $this->assertSame([], $this->policy->rawCandidates(['buttons' => [
            ['key' => 'transfer', 'enabled' => true],
        ]]));
    }

    public function test_accepts_candidate(): void
    {
        $this->policy->assertAssignable([7, 9], 9, 3, []);
        $this->assertTrue(true);
    }

    public function test_rejects_missing_assignee(): void
    {
        $this->expectExceptionMessage('assignee_id is required for transfer');
        $this->policy->assertAssignable([7], 0, 3, []);
    }

    public function test_rejects_self(): void
    {
        $this->expectExceptionMessage('不能转交给自己');
        $this->policy->assertAssignable([3, 7], 3, 3, []);
    }

    public function test_rejects_outsider(): void
    {
        // 候选名单是节点字段权限的边界，越过它转交等于把隐藏字段甩给了没被授权的人
        $this->expectExceptionMessage('该节点未把此人设为转交候选人');
        $this->policy->assertAssignable([7, 9], 11, 3, []);
    }

    public function test_rejects_existing_node_assignee(): void
    {
        // 会签下转给同节点已在办的人，他手上会出现两条待办、汇聚时还算两票
        $this->expectExceptionMessage('此人已是本节点的审批人，无需转交');
        $this->policy->assertAssignable([7, 9], 9, 3, [9]);
    }
}
