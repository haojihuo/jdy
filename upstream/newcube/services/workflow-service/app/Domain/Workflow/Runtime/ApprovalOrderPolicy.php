<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 依次审批的排队逻辑：某一位处理完之后轮到谁。
 *
 * 依次审批只把当前这一位的待办建出来。早先的做法是进节点时把所有人的待办一次性建齐、
 * 靠动作校验拦最小 seq，结果后面的人在待办里看得到、点得开、点同意才报错——
 * 既没挡住又说不清楚。
 *
 * 名册取自 node_run.assignee_ids，那是进节点时解析出来的有序全量名单，
 * 下标即 seq-1。转交只会按位置换人，不改变名册长度和顺序。
 */
final class ApprovalOrderPolicy
{
    /**
     * 下一位审批人；已经是最后一位时返回 null。
     *
     * @param  list<mixed>  $roster  节点的有序审批人名册
     * @param  int  $completedSeq  刚处理完的任务 seq（从 1 起）
     * @return array{seq: int, user_id: int}|null
     */
    public function nextApprover(array $roster, int $completedSeq): ?array
    {
        if ($completedSeq < 1) {
            return null;
        }

        // seq 从 1 起，所以刚处理完的那位下标是 completedSeq-1，下一位正好是 completedSeq
        return $this->approverFrom($roster, $completedSeq);
    }

    /**
     * 名册上从下标 $fromIndex 起的第一位有效审批人。
     *
     * 进节点时要取第一位（下标 0），取下一位时要从刚处理完的那位之后接着找，
     * 两处找人的规矩是同一套，脏值跳过的口径也必须一致。
     *
     * @param  list<mixed>  $roster
     * @return array{seq: int, user_id: int}|null
     */
    public function approverFrom(array $roster, int $fromIndex): ?array
    {
        $roster = array_values($roster);

        for ($i = max(0, $fromIndex); $i < count($roster); $i++) {
            $uid = $roster[$i];
            if (! is_numeric($uid) || (int) $uid <= 0) {
                // 名册里混进了脏值就跳过，不能让整条流程卡在这一位上
                continue;
            }

            return ['seq' => $i + 1, 'user_id' => (int) $uid];
        }

        return null;
    }

    /**
     * 把名册上某个位置的人换掉（转交用）。
     *
     * 不能拿「当前在办的任务」重建名册：依次审批下同一时刻只有一条在办，
     * 重建会把还没轮到的人整个丢掉；会签下则会丢掉已经处理完的人。
     *
     * @param  list<mixed>  $roster
     * @param  int  $seq  被替换的位置（从 1 起）
     * @return list<int>|null 位置对不上时返回 null，表示不要动名册
     */
    public function replaceAt(array $roster, int $seq, int $userId): ?array
    {
        $roster = array_values($roster);
        $index = $seq - 1;

        if ($userId <= 0 || $index < 0 || ! array_key_exists($index, $roster)) {
            return null;
        }

        $roster[$index] = $userId;

        return array_map(static fn ($uid): int => is_numeric($uid) ? (int) $uid : 0, $roster);
    }
}
