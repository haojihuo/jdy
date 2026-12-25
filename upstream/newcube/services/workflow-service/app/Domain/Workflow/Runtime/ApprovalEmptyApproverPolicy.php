<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 审批人为空时怎么办。
 *
 * 审批人是运行时才解析的：部门负责人可能那一级没设人、成员字段可能没填、指定的成员
 * 可能已经离职。这时候节点手上一个人都没有，必须就地了断——跳过或把流程停下来。
 * 带着空名单往下走建不出任何任务，节点要么无声通过、要么永远挂着。
 *
 * 三个可选项：skip 自动跳过、toMember 转交给指定成员、pause 流程暂停。
 * 「转交给应用主管理员」曾经在界面上出现过但从未实现，运行时一直当 skip 处理——
 * 配置的人想的是「找个人兜底」，实际却是「当批过了」，方向正好相反。该项已下线。
 */
final class ApprovalEmptyApproverPolicy
{
    /** 自动跳过该节点 */
    public const SKIP = 'skip';

    /** 流程暂停，等人把配置修好 */
    public const PAUSE = 'pause';

    /** 转交给指定成员 */
    public const TO_MEMBER = 'toMember';

    private const SUPPORTED = [self::SKIP, self::PAUSE, self::TO_MEMBER];

    /** 落进 node_run.result_payload 和动作流水的原因码 */
    private const REASONS = [
        self::SKIP => 'empty_approver',
        self::PAUSE => 'empty_approver_pause',
        self::TO_MEMBER => 'empty_fallback_member_unresolved',
    ];

    /**
     * 归一化快照里的取值。
     *
     * 没写过这一项的老快照按 skip，那是建节点时的默认值，不能借归一化改掉既有行为。
     * 写了但不认识的（已下线的 toAdmin、脏数据）一律按 pause：拿不准的时候把流程停下来，
     * 让人看见问题，总好过替他把审批节点放行了。
     */
    public function normalize(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return self::SKIP;
        }

        $policy = is_string($raw) ? $raw : '';

        return in_array($policy, self::SUPPORTED, true) ? $policy : self::PAUSE;
    }

    /** 要不要去解析兜底成员 */
    public function usesFallbackMembers(string $policy): bool
    {
        return $policy === self::TO_MEMBER;
    }

    /**
     * 兜底之后仍然没人时的收场方式。
     *
     * 只有明确选了「自动跳过」才跳过。选了转交给指定成员、结果那些人也解析不出来时同样暂停：
     * 配置的意图明摆着是要有人接手，静默放行与意图相反，而且没有任何痕迹能让人发现。
     */
    public function unresolvedOutcome(string $policy): string
    {
        return $policy === self::SKIP ? self::SKIP : self::PAUSE;
    }

    /** 这次了断的原因码 */
    public function reasonFor(string $policy): string
    {
        return self::REASONS[$policy] ?? self::REASONS[self::PAUSE];
    }
}
