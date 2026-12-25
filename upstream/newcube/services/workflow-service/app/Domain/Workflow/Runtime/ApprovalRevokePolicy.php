<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 撤回策略：流程设置里的撤回规则怎么读、当前这条实例还能不能撤。
 *
 * 撤回的主体是发起人、对象是整条实例，所以规则配在流程级而不是节点上——
 * 节点是审批人的坐标系，发起人不站在任何节点上。
 *
 * 规则是一条单调的进度阈值：流程越往前走撤回的代价越大。刻意不做「指定某几个
 * 节点可撤」，那种形式能配出「第 3 步不能撤、第 4 步又能撤」这类讲不通的组合，
 * 而且撤回规则是设计时定的，有条件分支在，设计时根本不知道单子会走哪条路。
 *
 * 这里只做纯判定，不碰数据库——「有没有人处理过」由调用方查出来后传进来。
 */
final class ApprovalRevokePolicy
{
    /** 不允许撤回 */
    public const RULE_NONE = 'none';

    /** 还没有人处理过时可撤回 */
    public const RULE_BEFORE_APPROVE = 'before_approve';

    /** 流程未结束就都可撤回 */
    public const RULE_ANY = 'any';

    private const RULES = [self::RULE_NONE, self::RULE_BEFORE_APPROVE, self::RULE_ANY];

    /** 节点解析不出审批人、流程停在半路 */
    private const STATUS_PAUSED = 'paused';

    /** 撤回只在这些状态下谈得上：已结束的单子要作废是另一回事（管理员终止） */
    private const REVOCABLE_STATUSES = ['running', 'returned', self::STATUS_PAUSED];

    /**
     * 读流程快照里的撤回规则。
     *
     * 老快照没有 settings，非法值也一并回落到不允许——撤回会作废别人手上的待办，
     * 拿不准的时候不放行。
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function ruleOf(array $snapshot): string
    {
        $settings = is_array($snapshot['settings'] ?? null) ? $snapshot['settings'] : [];
        $rule = (string) ($settings['revokeRule'] ?? self::RULE_NONE);

        return in_array($rule, self::RULES, true) ? $rule : self::RULE_NONE;
    }

    /**
     * 这条实例现在能不能撤。
     *
     * @param  string  $status  实例状态
     * @param  bool  $handled  是否已经有审批人做出过处理动作
     */
    public function canRevoke(string $rule, string $status, bool $handled): bool
    {
        if (! in_array($status, self::REVOCABLE_STATUSES, true)) {
            return false;
        }

        // 暂停是流程自己走不下去了：那一节解析不出审批人，也不会有人来处理。撤回规则约束的是
        // 「别人正拿着你的单子，别乱收」，这个前提在暂停态下根本不成立。再按规则拦着，
        // 发起人一个动作都没有，单子只能烂在那儿——撤回是它唯一的出口
        if ($status === self::STATUS_PAUSED) {
            return true;
        }

        return match ($rule) {
            self::RULE_ANY => true,
            self::RULE_BEFORE_APPROVE => ! $handled,
            default => false,
        };
    }

    /**
     * 不能撤时给出原因，供接口回话。
     */
    public function rejectReason(string $rule, string $status, bool $handled): string
    {
        if ($rule === self::RULE_NONE) {
            return '该流程未开启撤回';
        }
        if (! in_array($status, self::REVOCABLE_STATUSES, true)) {
            return '流程已结束，不能撤回';
        }
        if ($handled) {
            return '已有审批人处理过，按流程设置不能再撤回';
        }

        return '当前不能撤回';
    }
}
