<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalRollbackPolicy;
use Tests\TestCase;

/**
 * 退回策略：配置怎么读、候选目标怎么挑、重提走向怎么定。
 */
class ApprovalRollbackPolicyTest extends TestCase
{
    private ApprovalRollbackPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ApprovalRollbackPolicy;
    }

    public function test_rollback_is_off_when_node_has_no_rollback_button(): void
    {
        // 老流程的快照里没有 rollback 这一项，不能凭空多出一个退回入口
        $node = ['buttons' => [['key' => 'approve'], ['key' => 'reject']]];

        $this->assertFalse($this->policy->isButtonEnabled($node, 'rollback'));
        $this->assertSame([], $this->policy->selectTargets($node, $this->passed()));
    }

    public function test_approve_and_reject_stay_available_without_button_config(): void
    {
        $this->assertTrue($this->policy->isButtonEnabled([], 'approve'));
        $this->assertTrue($this->policy->isButtonEnabled([], 'reject'));
        $this->assertFalse($this->policy->isButtonEnabled([], 'rollback'));
    }

    public function test_missing_options_fall_back_to_conservative_defaults(): void
    {
        $config = $this->policy->configOf($this->node([]));

        $this->assertSame('all_before', $config['scope']);
        $this->assertSame('restart', $config['resumeMode']);
        $this->assertTrue($config['commentRequired']);
    }

    public function test_illegal_enum_values_fall_back_to_defaults(): void
    {
        $config = $this->policy->configOf($this->node(['scope' => 'whatever', 'resumeMode' => 'nope']));

        $this->assertSame('all_before', $config['scope']);
        $this->assertSame('restart', $config['resumeMode']);
    }

    public function test_all_before_lists_initiator_and_every_passed_node(): void
    {
        $targets = $this->policy->selectTargets($this->node(['scope' => 'all_before']), $this->passed());

        $this->assertSame(
            [ApprovalRollbackPolicy::TARGET_INITIATOR, 'approval_1', 'approval_2'],
            array_column($targets, 'node_id')
        );
    }

    public function test_prev_scope_keeps_only_the_last_passed_node(): void
    {
        $targets = $this->policy->selectTargets($this->node(['scope' => 'prev']), $this->passed());

        $this->assertSame(['approval_2'], array_column($targets, 'node_id'));
    }

    public function test_prev_scope_falls_back_to_initiator_at_the_first_node(): void
    {
        // 第一个审批节点前面没有别的审批节点，「上一节点」就是发起环节
        $targets = $this->policy->selectTargets($this->node(['scope' => 'prev']), []);

        $this->assertSame([ApprovalRollbackPolicy::TARGET_INITIATOR], array_column($targets, 'node_id'));
    }

    public function test_resume_mode_is_irrelevant_when_returning_to_a_node(): void
    {
        $mode = $this->policy->resolveResumeMode(
            $this->node(['resumeMode' => 'actor']),
            'approval_1',
            null
        );

        $this->assertSame('restart', $mode);
    }

    public function test_designer_configured_resume_mode_wins(): void
    {
        $mode = $this->policy->resolveResumeMode(
            $this->node(['resumeMode' => 'current']),
            ApprovalRollbackPolicy::TARGET_INITIATOR,
            'restart'
        );

        $this->assertSame('current', $mode);
    }

    public function test_actor_choice_is_used_when_designer_defers_the_decision(): void
    {
        $mode = $this->policy->resolveResumeMode(
            $this->node(['resumeMode' => 'actor']),
            ApprovalRollbackPolicy::TARGET_INITIATOR,
            'current'
        );

        $this->assertSame('current', $mode);
    }

    public function test_actor_must_choose_when_designer_defers_the_decision(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->policy->resolveResumeMode(
            $this->node(['resumeMode' => 'actor']),
            ApprovalRollbackPolicy::TARGET_INITIATOR,
            null
        );
    }

    /**
     * @param  array<string, mixed>  $rollback
     * @return array<string, mixed>
     */
    private function node(array $rollback): array
    {
        return [
            'id' => 'approval_3',
            'type' => 'approval',
            'buttons' => [
                ['key' => 'approve', 'enabled' => true],
                ['key' => 'rollback', 'enabled' => true] + $rollback,
            ],
        ];
    }

    /** @return list<array{node_id: string, node_name: string}> */
    private function passed(): array
    {
        return [
            ['node_id' => 'approval_1', 'node_name' => '组长审批'],
            ['node_id' => 'approval_2', 'node_name' => '经理审批'],
        ];
    }
}
