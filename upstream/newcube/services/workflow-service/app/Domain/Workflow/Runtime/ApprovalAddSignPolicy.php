<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 加签策略：节点上能加谁、加签方式怎么定、加进来合不合法。
 *
 * 两条设计：
 *
 * 一是候选人在设计时圈定。加签人完整继承本节点的字段权限（能看到什么、能改什么都一样），
 * 放开成全员就等于让每个审批人都能把带隐藏字段的单子塞给任意同事，节点上那套字段权限就白配了。
 * 这一点和转交同源，所以两者共用同一套候选人配置形态。
 *
 * 二是加签方式由节点的多人审批策略决定，不给设计者第三个开关：
 *
 *   或签 —— 前加签 / 后加签。或签下加个平级审批人没有意义（谁批都能过），必须给方向。
 *   会签 —— 新增负责人（parallel）。会签下所有人本来就都要批，方向反而没有意义。
 *   依次 —— 前加签 / 后加签。顺序本身就是语义，插在我前面还是后面是明确的。
 *
 * 这里只做纯判定，不碰数据库；候选 id 的规范化交给 ApproverResolver，与审批人同一套口径。
 */
final class ApprovalAddSignPolicy
{
    /** 一次加签最多加几个人 */
    public const MAX_PER_ACTION = 20;

    /** 一个节点累计最多加进来几个人 */
    public const MAX_PER_NODE = 200;

    /**
     * 该策略下允许的加签方式。
     *
     * 「会签没有方向」的前提是真的有多个人：只有一个审批人时，三种策略跑起来完全一样，
     * 而单人节点恰恰是最需要方向的场景（我先请人看一眼，或我批完再让人签一下）。
     * 所以只有多人会签才收敛成无方向的「新增负责人」。
     *
     * @param  int  $approverCount  节点进入时定下的原始审批人数
     * @return list<string>
     */
    public function modesFor(string $strategy, int $approverCount): array
    {
        return $strategy === 'all' && $approverCount > 1 ? ['parallel'] : ['before', 'after'];
    }

    /**
     * 把操作人传上来的加签方式收敛成合法值。
     *
     * 多人会签没有方向可选，传什么都按 parallel 处理；其余情形必须明确给方向，
     * 缺省成某一个方向会让流程走向和操作人的预期不一致，宁可报错。
     *
     * @throws \InvalidArgumentException
     */
    public function resolveMode(string $strategy, int $approverCount, string $requested): string
    {
        $allowed = $this->modesFor($strategy, $approverCount);
        if ($allowed === ['parallel']) {
            return 'parallel';
        }

        if (! in_array($requested, $allowed, true)) {
            throw new \InvalidArgumentException('请选择加签方式：前加签或后加签');
        }

        return $requested;
    }

    /**
     * 取节点上配置的加签候选人原始列表。
     *
     * @param  array<string, mixed>  $node
     * @return list<mixed>
     */
    public function rawCandidates(array $node): array
    {
        $buttons = is_array($node['buttons'] ?? null) ? $node['buttons'] : [];
        foreach ($buttons as $btn) {
            if (! is_array($btn) || ($btn['key'] ?? '') !== 'addSign') {
                continue;
            }
            if (($btn['enabled'] ?? false) !== true) {
                return [];
            }
            $candidates = $btn['candidates'] ?? null;

            return is_array($candidates) ? array_values($candidates) : [];
        }

        return [];
    }

    /**
     * 加签人是否可以加进来。
     *
     * @param  list<int>  $assigneeIds  本次要加的人，已规范为平台 user_id
     * @param  list<int>  $candidateIds  设计时圈定的候选人，已规范为平台 user_id
     * @param  list<int>  $nodeAssigneeIds  本节点已经在队列里的人（含在办、含还没轮到的、含此前加进来的）
     * @param  int  $addedSoFar  本节点此前已经加签进来的人数
     *
     * @throws \InvalidArgumentException
     */
    public function assertAddable(
        array $assigneeIds,
        array $candidateIds,
        int $actorId,
        array $nodeAssigneeIds,
        int $addedSoFar,
    ): void {
        if ($assigneeIds === []) {
            throw new \InvalidArgumentException('请选择加签人');
        }
        if (count($assigneeIds) !== count(array_unique($assigneeIds))) {
            throw new \InvalidArgumentException('加签人不能重复');
        }
        if (count($assigneeIds) > self::MAX_PER_ACTION) {
            throw new \InvalidArgumentException('一次最多加签 '.self::MAX_PER_ACTION.' 人');
        }
        if ($addedSoFar + count($assigneeIds) > self::MAX_PER_NODE) {
            throw new \InvalidArgumentException('本节点加签人数已达上限 '.self::MAX_PER_NODE.' 人');
        }

        foreach ($assigneeIds as $uid) {
            if ($uid <= 0) {
                throw new \InvalidArgumentException('加签人不合法');
            }
            if ($uid === $actorId) {
                throw new \InvalidArgumentException('不能加签给自己');
            }
            if (! in_array($uid, $candidateIds, true)) {
                throw new \InvalidArgumentException('该节点未把此人设为加签候选人');
            }
            // 已经在本节点队列里的人再加一遍，会让他手上出现两条待办、汇聚时也算两票
            if (in_array($uid, $nodeAssigneeIds, true)) {
                throw new \InvalidArgumentException('此人已是本节点的审批人，无需加签');
            }
        }
    }

    /**
     * 发起加签的那条任务本身合不合法。
     *
     * @param  string|null  $hostSignMode  发起人手上这条任务的 sign_mode，非空说明它自己就是加签来的
     * @param  int  $openChildren  这条任务名下还没处理完的加签任务数
     *
     * @throws \InvalidArgumentException
     */
    public function assertCanAddSign(?string $hostSignMode, int $openChildren): void
    {
        // 加签人不能再加签：套娃下去责任链会散掉，谁在等谁没人说得清
        if ($hostSignMode !== null && $hostSignMode !== '') {
            throw new \InvalidArgumentException('加签人不能再次加签');
        }
        if ($openChildren > 0) {
            throw new \InvalidArgumentException('上一次加签还没处理完，暂时不能再加签');
        }
    }
}
