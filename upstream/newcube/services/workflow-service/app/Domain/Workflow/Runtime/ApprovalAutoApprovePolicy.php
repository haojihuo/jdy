<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 自动审批：这一节点上哪些人不用再点一次同意。
 *
 * 判定按人不按节点。节点上配了三个人、其中一个刚在上一节点批过，那就只有他这一条
 * 待办自动通过，另外两人照常审；整节跳过等于把另外两人的审批权一并吞掉。
 *
 * 两条规则都只回答同一个问题——这个人此刻还有没有必要再看一遍：
 * initiator 是单子本来就是他发的，adjacent 是上一节点刚经他手。
 */
final class ApprovalAutoApprovePolicy
{
    /** 规则 → 写进任务意见的理由；轨迹上直接显示，别让人以为是本人点的 */
    private const REASONS = [
        'initiator' => '发起人本人',
        'adjacent' => '与上一节点审批人相同',
    ];

    /**
     * 节点上开了哪几条自动审批规则。
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    public function rulesOf(array $node): array
    {
        $advanced = is_array($node['advanced'] ?? null) ? $node['advanced'] : [];
        $raw = $advanced['autoApprove'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $rules = [];
        foreach ($raw as $rule) {
            if (is_string($rule) && isset(self::REASONS[$rule]) && ! in_array($rule, $rules, true)) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * adjacent 没开就不必去查上一节点是谁处理的，省一次跨表查询。
     *
     * @param  list<string>  $rules
     */
    public function needsPreviousHandlers(array $rules): bool
    {
        return in_array('adjacent', $rules, true);
    }

    /**
     * 名单里哪些人自动通过，以及各自的理由。
     *
     * @param  list<mixed>  $assignees
     * @param  list<string>  $rules
     * @param  list<int>  $previousHandlers  上一个走完的审批节点的实际处理人
     * @return array<int, string> user_id => 理由
     */
    public function targets(array $assignees, array $rules, int $initiatorId, array $previousHandlers): array
    {
        if ($rules === []) {
            return [];
        }

        $targets = [];
        foreach ($assignees as $raw) {
            $uid = is_numeric($raw) ? (int) $raw : 0;
            if ($uid <= 0 || isset($targets[$uid])) {
                continue;
            }

            $reason = $this->reasonFor($uid, $rules, $initiatorId, $previousHandlers);
            if ($reason !== null) {
                $targets[$uid] = $reason;
            }
        }

        return $targets;
    }

    /**
     * 某个人自动通过的理由；一条规则都不满足时返回 null。
     *
     * 两条同时命中时报「发起人本人」：那是更根本的原因——他在上一节点也是凭这条过的，
     * 写成「与上一节点相同」等于把线索往回指一层。
     *
     * @param  list<string>  $rules
     * @param  list<int>  $previousHandlers
     */
    public function reasonFor(int $userId, array $rules, int $initiatorId, array $previousHandlers): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        if ($initiatorId > 0 && $userId === $initiatorId && in_array('initiator', $rules, true)) {
            return self::REASONS['initiator'];
        }
        if (in_array('adjacent', $rules, true) && in_array($userId, $previousHandlers, true)) {
            return self::REASONS['adjacent'];
        }

        return null;
    }
}
