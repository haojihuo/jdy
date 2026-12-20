<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalOrderPolicy;
use Tests\TestCase;

class ApprovalOrderPolicyTest extends TestCase
{
    private ApprovalOrderPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ApprovalOrderPolicy;
    }

    public function test_first_approver_hands_over_to_the_second(): void
    {
        $this->assertSame(
            ['seq' => 2, 'user_id' => 22],
            $this->policy->nextApprover([11, 22, 33], 1)
        );
    }

    public function test_last_approver_ends_the_node(): void
    {
        $this->assertNull($this->policy->nextApprover([11, 22, 33], 3));
    }

    public function test_single_approver_ends_the_node_immediately(): void
    {
        $this->assertNull($this->policy->nextApprover([11], 1));
    }

    public function test_empty_roster_has_nobody_next(): void
    {
        $this->assertNull($this->policy->nextApprover([], 1));
    }

    public function test_dirty_roster_entries_are_skipped(): void
    {
        // 名册里混进 0/null 时要越过去，不能让流程卡在这一位上
        $this->assertSame(
            ['seq' => 4, 'user_id' => 44],
            $this->policy->nextApprover([11, 0, null, 44], 1)
        );
    }

    public function test_roster_of_only_dirty_tail_ends_the_node(): void
    {
        $this->assertNull($this->policy->nextApprover([11, 0, null], 1));
    }

    public function test_seq_out_of_range_has_nobody_next(): void
    {
        $this->assertNull($this->policy->nextApprover([11, 22], 9));
        $this->assertNull($this->policy->nextApprover([11, 22], 0));
    }

    public function test_string_ids_from_json_are_normalized(): void
    {
        $this->assertSame(
            ['seq' => 2, 'user_id' => 22],
            $this->policy->nextApprover(['11', '22'], 1)
        );
    }

    public function test_replace_swaps_the_position_in_place(): void
    {
        // 转交只换人，队列长度和顺序都不能变
        $this->assertSame([11, 99, 33], $this->policy->replaceAt([11, 22, 33], 2, 99));
    }

    public function test_replace_keeps_the_tail_reachable(): void
    {
        $roster = $this->policy->replaceAt([11, 22], 1, 99);
        $this->assertSame([99, 22], $roster);
        $this->assertSame(['seq' => 2, 'user_id' => 22], $this->policy->nextApprover($roster, 1));
    }

    public function test_replace_ignores_positions_outside_the_roster(): void
    {
        $this->assertNull($this->policy->replaceAt([11, 22], 3, 99));
        $this->assertNull($this->policy->replaceAt([11, 22], 0, 99));
        $this->assertNull($this->policy->replaceAt([], 1, 99));
    }

    public function test_replace_rejects_invalid_user(): void
    {
        $this->assertNull($this->policy->replaceAt([11, 22], 1, 0));
    }
}
