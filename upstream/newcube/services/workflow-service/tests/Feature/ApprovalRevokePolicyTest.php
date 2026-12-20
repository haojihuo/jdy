<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalRevokePolicy;
use Tests\TestCase;

/**
 * 撤回策略：规则怎么读、什么进度还允许撤。
 */
class ApprovalRevokePolicyTest extends TestCase
{
    private ApprovalRevokePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ApprovalRevokePolicy;
    }

    public function test_old_snapshot_without_settings_falls_back_to_none(): void
    {
        // 撤回会作废别人手上的待办，老快照读不出规则时不放行
        $this->assertSame(ApprovalRevokePolicy::RULE_NONE, $this->policy->ruleOf(['nodes' => []]));
    }

    public function test_illegal_rule_falls_back_to_none(): void
    {
        $this->assertSame(
            ApprovalRevokePolicy::RULE_NONE,
            $this->policy->ruleOf(['settings' => ['revokeRule' => 'whatever']])
        );
    }

    public function test_configured_rule_is_read(): void
    {
        $this->assertSame(
            ApprovalRevokePolicy::RULE_ANY,
            $this->policy->ruleOf(['settings' => ['revokeRule' => 'any']])
        );
    }

    public function test_none_rule_blocks_everything(): void
    {
        $this->assertFalse($this->policy->canRevoke(ApprovalRevokePolicy::RULE_NONE, 'running', false));
        $this->assertFalse($this->policy->canRevoke(ApprovalRevokePolicy::RULE_NONE, 'returned', false));
    }

    public function test_before_approve_rule_only_holds_until_someone_acts(): void
    {
        $rule = ApprovalRevokePolicy::RULE_BEFORE_APPROVE;

        $this->assertTrue($this->policy->canRevoke($rule, 'running', false));
        $this->assertFalse($this->policy->canRevoke($rule, 'running', true));
    }

    public function test_any_rule_allows_revoke_after_someone_acts(): void
    {
        $this->assertTrue($this->policy->canRevoke(ApprovalRevokePolicy::RULE_ANY, 'running', true));
    }

    public function test_returned_instances_are_still_revocable(): void
    {
        // 退回给发起人时球就在他手上，这时候撤回反而是最自然的一步
        $this->assertTrue($this->policy->canRevoke(ApprovalRevokePolicy::RULE_ANY, 'returned', true));
    }

    public function test_paused_instances_are_revocable_regardless_of_rule(): void
    {
        // 暂停意味着这一节解析不出审批人、不会有人来处理。撤回规则挡的是「别人正在处理」，
        // 前提不成立；再拦着发起人就一个动作都没有了
        $this->assertTrue($this->policy->canRevoke(ApprovalRevokePolicy::RULE_NONE, 'paused', false));
        $this->assertTrue($this->policy->canRevoke(ApprovalRevokePolicy::RULE_BEFORE_APPROVE, 'paused', true));
    }

    public function test_finished_instances_cannot_be_revoked(): void
    {
        foreach (['approved', 'rejected', 'revoked', 'cancelled'] as $status) {
            $this->assertFalse(
                $this->policy->canRevoke(ApprovalRevokePolicy::RULE_ANY, $status, false),
                "status {$status} should not be revocable"
            );
        }
    }

    public function test_reject_reason_tells_the_rule_apart_from_the_progress(): void
    {
        $this->assertSame(
            '该流程未开启撤回',
            $this->policy->rejectReason(ApprovalRevokePolicy::RULE_NONE, 'running', false)
        );
        $this->assertSame(
            '流程已结束，不能撤回',
            $this->policy->rejectReason(ApprovalRevokePolicy::RULE_ANY, 'approved', false)
        );
        $this->assertSame(
            '已有审批人处理过，按流程设置不能再撤回',
            $this->policy->rejectReason(ApprovalRevokePolicy::RULE_BEFORE_APPROVE, 'running', true)
        );
    }
}
