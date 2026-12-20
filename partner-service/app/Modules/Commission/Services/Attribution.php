<?php

namespace App\Modules\Commission\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 付款时刻的推荐归属（契约 product/20 §1 第 4 条）：只认 pr_bindings 中的有效记录（ACTIVE）。
 *
 *   - 没有归属 → no_binding；当前是孤儿 / 已解绑 → orphan / unbound（新发生的付款不分）；
 *   - 付款早于绑定 → bound_after_payment；
 *   - 付款之后归属才被改绑 / 解绑 / 转孤儿（billing 重试晚到）：按付款时刻那时的伙伴算（取付款后最早一条已执行变更的 from_subject_id）；
 *   - 伙伴主体被拉黑 → subject_inactive；付款那一刻伙伴没有合作等级（N1 tierAt 回 NONE）→ not_partner_at_payment。
 * 已经计提的不追回（那是 billing 的事，这里只回答「付款这一刻算谁的」）。
 */
class Attribution
{
    public function __construct(private readonly TierLookup $tiers) {}

    /** @return array<string, mixed>|null  null = 等级取不到（N1 接口异常），调用方回 503 让 billing 重试 */
    public function at(int $companyId, Carbon $at): ?array
    {
        $no = fn (string $reason) => ['attributed' => false, 'reason' => $reason, 'company_id' => $companyId];
        $b = DB::table('pr_bindings')->where('company_id', $companyId)->first();
        if ($b === null) {
            return $no('no_binding');
        }
        $subjectId = (int) $b->subject_id;
        $status = (string) $b->status;
        // 付款之后才发生的变更：付款那一刻的归属是那次变更之前的伙伴（变更前一定是 ACTIVE）。改绑会重置 bound_at，所以先看变更
        $later = DB::table('pr_binding_changes')->where('company_id', $companyId)->where('status', 'EXECUTED')
            ->whereIn('action', ['REBIND', 'UNBIND', 'ORPHAN', 'COMPANY_REQUEST'])->where('updated_at', '>', $at)
            ->whereNotNull('from_subject_id')->orderBy('updated_at')->orderBy('id')->first();
        if ($later !== null) {
            $subjectId = (int) $later->from_subject_id;
            $status = 'ACTIVE';
        } elseif (Carbon::parse($b->bound_at)->gt($at)) {
            return $no('bound_after_payment');
        }
        if ($status !== 'ACTIVE') {
            return $no(strtolower($status));
        }
        $subject = DB::table('pt_subjects')->where('id', $subjectId)->first();
        if ($subject === null) {
            return $no('subject_missing');
        }
        if ($subject->status === 'BLACKLISTED') {
            return $no('subject_inactive');
        }
        $tier = $this->tiers->at($subjectId, $at);
        if ($tier === null) {
            return null;
        }
        if ($tier['code'] === 'NONE') {
            // N1：付款那一刻还不是合作伙伴 / 已退出（等级时间线上没有等级）→ 不分
            return $no('not_partner_at_payment');
        }

        return [
            'attributed' => true,
            'company_id' => $companyId,
            'subject_id' => $subjectId,
            'partner_company_id' => $subject->company_id !== null ? (int) $subject->company_id : null,
            'binding_id' => (int) $b->id,
            'membership_id' => $b->membership_id !== null ? (int) $b->membership_id : null,
            'bound_at' => Carbon::parse($b->bound_at)->toIso8601String(),
            'tier' => $tier,
        ];
    }
}
