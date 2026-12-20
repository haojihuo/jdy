<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalAutoApprovePolicy;
use Tests\TestCase;

class ApprovalAutoApprovePolicyTest extends TestCase
{
    private ApprovalAutoApprovePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ApprovalAutoApprovePolicy;
    }

    private function node(mixed $autoApprove): array
    {
        return ['id' => 'n1', 'advanced' => ['autoApprove' => $autoApprove]];
    }

    public function test_reads_rules_from_advanced_settings(): void
    {
        $this->assertSame(['initiator', 'adjacent'], $this->policy->rulesOf($this->node(['initiator', 'adjacent'])));
        $this->assertSame(['adjacent'], $this->policy->rulesOf($this->node(['adjacent'])));
    }

    public function test_no_settings_means_no_rule(): void
    {
        $this->assertSame([], $this->policy->rulesOf([]));
        $this->assertSame([], $this->policy->rulesOf($this->node([])));
        $this->assertSame([], $this->policy->rulesOf($this->node('initiator')));
    }

    public function test_unknown_and_duplicated_rules_are_dropped(): void
    {
        // 快照是历史数据，读到什么都不能让引擎按未知规则放行
        $this->assertSame(['initiator'], $this->policy->rulesOf($this->node(['initiator', 'whatever', 'initiator'])));
    }

    public function test_previous_handlers_only_needed_by_adjacent_rule(): void
    {
        $this->assertTrue($this->policy->needsPreviousHandlers(['adjacent']));
        $this->assertFalse($this->policy->needsPreviousHandlers(['initiator']));
    }

    public function test_only_the_matching_person_is_auto_approved(): void
    {
        // 按人不按节点：同节点另外两人照常审
        $targets = $this->policy->targets([11, 22, 33], ['initiator'], 22, []);

        $this->assertSame([22], array_keys($targets));
        $this->assertSame('发起人本人', $targets[22]);
    }

    public function test_adjacent_matches_previous_node_handlers(): void
    {
        $targets = $this->policy->targets([11, 22], ['adjacent'], 99, [22]);

        $this->assertSame(['与上一节点审批人相同'], array_values($targets));
    }

    public function test_rules_not_enabled_means_nobody_is_auto_approved(): void
    {
        $this->assertSame([], $this->policy->targets([11], [], 11, [11]));
        // 只开了相邻，发起人本人不该被顺带放过
        $this->assertSame([], $this->policy->targets([11], ['adjacent'], 11, []));
        // 只开了发起人，上一节点处理过也照样要审
        $this->assertSame([], $this->policy->targets([11], ['initiator'], 99, [11]));
    }

    public function test_initiator_wins_when_both_rules_hit(): void
    {
        // 他在上一节点也是凭「发起人」过的，报相邻等于把线索往回指一层
        $targets = $this->policy->targets([7], ['initiator', 'adjacent'], 7, [7]);

        $this->assertSame('发起人本人', $targets[7]);
    }

    public function test_dirty_assignees_are_ignored(): void
    {
        $this->assertSame([], $this->policy->targets([0, -1, 'x', null], ['initiator'], 0, []));
    }

    public function test_duplicated_assignee_yields_one_entry(): void
    {
        $targets = $this->policy->targets([5, 5], ['initiator'], 5, []);

        $this->assertCount(1, $targets);
    }

    public function test_anonymous_initiator_never_matches(): void
    {
        // initiator_id 缺失时不能让 0 == 0 把整节点放过去
        $this->assertNull($this->policy->reasonFor(0, ['initiator'], 0, []));
    }
}
