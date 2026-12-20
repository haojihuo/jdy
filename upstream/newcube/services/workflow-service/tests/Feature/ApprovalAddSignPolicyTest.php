<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalAddSignPolicy;
use Tests\TestCase;

class ApprovalAddSignPolicyTest extends TestCase
{
    private ApprovalAddSignPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ApprovalAddSignPolicy;
    }

    public function test_multi_approver_countersign_has_no_direction(): void
    {
        $this->assertSame(['parallel'], $this->policy->modesFor('all', 3));
    }

    public function test_single_approver_node_keeps_direction(): void
    {
        // 单人节点上 all/any/order 跑起来一样，此时方向才是有用的那个语义
        $this->assertSame(['before', 'after'], $this->policy->modesFor('all', 1));
    }

    public function test_any_and_order_are_directional(): void
    {
        $this->assertSame(['before', 'after'], $this->policy->modesFor('any', 3));
        $this->assertSame(['before', 'after'], $this->policy->modesFor('order', 3));
    }

    public function test_countersign_collapses_any_request_to_parallel(): void
    {
        $this->assertSame('parallel', $this->policy->resolveMode('all', 3, 'before'));
        $this->assertSame('parallel', $this->policy->resolveMode('all', 3, ''));
    }

    public function test_directional_node_requires_explicit_mode(): void
    {
        $this->assertSame('before', $this->policy->resolveMode('any', 2, 'before'));
        $this->assertSame('after', $this->policy->resolveMode('order', 2, 'after'));

        $this->expectException(\InvalidArgumentException::class);
        $this->policy->resolveMode('any', 2, 'parallel');
    }

    public function test_candidates_come_from_the_enabled_button(): void
    {
        $node = ['buttons' => [
            ['key' => 'transfer', 'enabled' => true, 'candidates' => [['user_id' => 9]]],
            ['key' => 'addSign', 'enabled' => true, 'candidates' => [['user_id' => 11], ['user_id' => 22]]],
        ]];

        $this->assertSame([['user_id' => 11], ['user_id' => 22]], $this->policy->rawCandidates($node));
    }

    public function test_disabled_or_missing_button_yields_no_candidates(): void
    {
        $this->assertSame([], $this->policy->rawCandidates([
            'buttons' => [['key' => 'addSign', 'enabled' => false, 'candidates' => [['user_id' => 11]]]],
        ]));
        $this->assertSame([], $this->policy->rawCandidates(['buttons' => []]));
        $this->assertSame([], $this->policy->rawCandidates([]));
    }

    public function test_accepts_candidates_outside_the_node(): void
    {
        $this->policy->assertAddable([11, 22], [11, 22, 33], 7, [8], 0);
        $this->addToAssertionCount(1);
    }

    public function test_rejects_empty_selection(): void
    {
        $this->expectExceptionMessage('请选择加签人');
        $this->policy->assertAddable([], [11], 7, [], 0);
    }

    public function test_rejects_duplicates_in_one_action(): void
    {
        $this->expectExceptionMessage('加签人不能重复');
        $this->policy->assertAddable([11, 11], [11], 7, [], 0);
    }

    public function test_rejects_self(): void
    {
        $this->expectExceptionMessage('不能加签给自己');
        $this->policy->assertAddable([7], [7, 11], 7, [], 0);
    }

    public function test_rejects_people_outside_the_candidate_list(): void
    {
        $this->expectExceptionMessage('该节点未把此人设为加签候选人');
        $this->policy->assertAddable([99], [11, 22], 7, [], 0);
    }

    public function test_rejects_people_already_queued_on_the_node(): void
    {
        // 依次审批下排在后面的人、还没激活的后加签人，都算已经在队列里
        $this->expectExceptionMessage('此人已是本节点的审批人');
        $this->policy->assertAddable([22], [11, 22], 7, [22], 0);
    }

    public function test_rejects_more_than_twenty_per_action(): void
    {
        $ids = range(1000, 1020);
        $this->expectExceptionMessage('一次最多加签 20 人');
        $this->policy->assertAddable($ids, $ids, 7, [], 0);
    }

    public function test_rejects_when_node_total_would_exceed_the_cap(): void
    {
        $this->expectExceptionMessage('本节点加签人数已达上限');
        $this->policy->assertAddable([11], [11], 7, [], ApprovalAddSignPolicy::MAX_PER_NODE);
    }

    public function test_add_signer_cannot_add_again(): void
    {
        $this->expectExceptionMessage('加签人不能再次加签');
        $this->policy->assertCanAddSign('before', 0);
    }

    public function test_cannot_add_while_previous_add_sign_is_open(): void
    {
        $this->expectExceptionMessage('上一次加签还没处理完');
        $this->policy->assertCanAddSign(null, 1);
    }

    public function test_ordinary_approver_with_no_open_add_sign_may_add(): void
    {
        $this->policy->assertCanAddSign(null, 0);
        $this->policy->assertCanAddSign('', 0);
        $this->addToAssertionCount(1);
    }
}
