<?php

namespace App\Domain\Composer;

use App\Domain\Generation\Approver\ApproverFix;
use App\Domain\Generation\Approver\ApproverGap;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\ChangeDiff;

/**
 * 发布 / 同步之前最后看一眼「指定的人」：步骤里有没有人、人还在不在、用户点名的设上没有。
 *
 * 有问题就不让发布并说清楚是哪一步，不悄悄发布一个没人审批的流程。通讯录问不到时也不放行（问不到 ≠ 没问题）。
 */
class ApproverCheck
{
    public function __construct(private readonly PeopleDirectory $people) {}

    /**
     * @return array{code: string, message: string, problems: list<string>, can_ignore: bool, status: int}|null
     */
    public function problem(int $sessionId, Blueprint $bp, int $companyId, int $viewerId, bool $ignoreUnmet = false): ?array
    {
        // 没艾特过人的会话，发布和以前一样，不去查通讯录；只有「指定的人」却一个人都没有的步骤照样拦（发布出去就没人审批）
        $used = Mentions::of($sessionId)->isNotEmpty();
        $empty = [];
        $gone = [];
        $seen = [];
        foreach ($bp->approvalFlows() as $flow) {
            $form = (string) ($bp->findColumn((string) ($flow['__columnKey'] ?? ''))['name'] ?? '审批');
            foreach (ChangeDiff::flat((array) ($flow['flow']['nodes'] ?? [])) as $node) {
                if (($node['type'] ?? '') !== 'approval') {
                    continue;
                }
                $where = '「'.$form.'」的「'.($node['name'] ?? '审批').'」';
                foreach (['approver' => '审批人', 'cc' => '抄送人'] as $key => $what) {
                    $src = is_array($node[$key] ?? null) ? $node[$key] : [];
                    if (($src['mode'] ?? '') !== 'member') {
                        continue;
                    }
                    $members = array_values(array_filter((array) ($src['members'] ?? []), 'is_array'));
                    if ($members === [] && $key === 'approver') {
                        $empty[] = $where.'还没有审批人';
                    }
                    foreach ($used ? $members : [] as $m) {
                        $uid = (int) ($m['user_id'] ?? 0);
                        try {
                            $seen[$uid] ??= $this->active($companyId, $viewerId, $m) ? 'ok' : 'gone';
                        } catch (DirectoryUnavailable) {
                            return self::result('APPROVER_UNCHECKED', '暂时查不到组织成员，没法确认审批人还在不在，所以没有发布。请稍后再试一次。', [], false, 503);
                        }
                        if ($seen[$uid] === 'gone') {
                            $gone[] = $where.'的'.$what.' '.(PeopleDirectory::clean((string) ($m['name'] ?? '')) ?: '（没有名字）').' 已离职或停用';
                        }
                    }
                }
            }
        }
        $bad = array_values(array_unique([...$empty, ...$gone]));
        if ($bad !== []) {
            // 不能就这样发布，但要说得出怎么办：新界面按 steps 画按钮，老界面照着回复也能改（E3 ApproverFix）
            $left = array_map('intval', array_keys($seen, 'gone', true));
            $gaps = ApproverGap::of($bp, $left);

            return self::result('APPROVER_INVALID', '还不能发布：'.implode('；', $bad).'。'.($gaps === [] ? '请重新指定一位，再发布。' : ApproverFix::howTo($gaps)), $bad, false, 422)
                + ['steps' => ApproverGap::choices($bp, $gaps), 'gone' => $left];
        }
        $unmet = $ignoreUnmet || ! $used ? [] : MentionWishes::unmetInSession($sessionId, $bp);

        return $unmet === [] ? null : self::result(
            'MENTION_UNMET', '先没有发布：'.implode('', $unmet).'可以在对话里再说一次；如果只是提到他、不是要他审批，可以忽略这一条继续发布。', $unmet, true, 422,
        );
    }

    private function active(int $companyId, int $viewerId, array $m): bool
    {
        $uid = (int) ($m['user_id'] ?? 0);
        $iam = (int) ($m['iam_user_id'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        if ($iam > 0) {
            return $this->people->verify($companyId, $viewerId, $uid, $iam) !== null;
        }

        // 老数据没带成员编号：按名字找，编号对得上才算
        return in_array($uid, array_column($this->people->named($companyId, $viewerId, (string) ($m['name'] ?? '')), 'user_id'), true);
    }

    private static function result(string $code, string $message, array $problems, bool $canIgnore, int $status): array
    {
        return ['code' => $code, 'message' => $message, 'problems' => $problems, 'can_ignore' => $canIgnore, 'status' => $status];
    }
}
