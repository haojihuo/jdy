<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalEmptyApproverPolicy;
use Tests\TestCase;

class ApprovalEmptyApproverPolicyTest extends TestCase
{
    private ApprovalEmptyApproverPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ApprovalEmptyApproverPolicy;
    }

    public function test_supported_values_pass_through(): void
    {
        $this->assertSame('skip', $this->policy->normalize('skip'));
        $this->assertSame('toMember', $this->policy->normalize('toMember'));
        $this->assertSame('pause', $this->policy->normalize('pause'));
    }

    public function test_missing_value_keeps_the_old_default(): void
    {
        // 老快照没写过这一项，归一化不能借机改掉既有行为
        $this->assertSame('skip', $this->policy->normalize(null));
        $this->assertSame('skip', $this->policy->normalize(''));
    }

    public function test_retired_to_admin_falls_back_to_pause(): void
    {
        // 该项运行时从未实现、一直按跳过处理，方向与配置意图相反
        $this->assertSame('pause', $this->policy->normalize('toAdmin'));
    }

    public function test_unknown_values_fall_back_to_pause(): void
    {
        // 拿不准的时候把流程停下来，不替人放行审批节点
        $this->assertSame('pause', $this->policy->normalize('whatever'));
        $this->assertSame('pause', $this->policy->normalize(123));
        $this->assertSame('pause', $this->policy->normalize(['skip']));
    }

    public function test_only_to_member_resolves_fallback_members(): void
    {
        $this->assertTrue($this->policy->usesFallbackMembers('toMember'));
        $this->assertFalse($this->policy->usesFallbackMembers('skip'));
        $this->assertFalse($this->policy->usesFallbackMembers('pause'));
    }

    public function test_only_skip_lets_the_node_through(): void
    {
        $this->assertSame('skip', $this->policy->unresolvedOutcome('skip'));
        $this->assertSame('pause', $this->policy->unresolvedOutcome('pause'));
    }

    public function test_unresolvable_fallback_members_pause_instead_of_skipping(): void
    {
        // 选了转交给指定成员就说明不想放行，那些人也没了不该反倒变成自动通过
        $this->assertSame('pause', $this->policy->unresolvedOutcome('toMember'));
    }

    public function test_reason_tells_the_three_cases_apart(): void
    {
        $this->assertSame('empty_approver', $this->policy->reasonFor('skip'));
        $this->assertSame('empty_approver_pause', $this->policy->reasonFor('pause'));
        $this->assertSame('empty_fallback_member_unresolved', $this->policy->reasonFor('toMember'));
    }
}
