<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴申诉（P4 §5.4）：对扣分事件 / 处罚单 / 违约账单 / 评价 / 人工标签。
 * 同一对象只能申诉一次（唯一键），复核为终局；复核人 ≠ 原操作人（DUAL_REVIEW_REQUIRED）。
 * 申诉中：扣分照常计入但标 APPEALING；资金只冻结不扣划；分数触发的降档效果不执行（A 的 PENALTY_APPEALING 标记）。
 */
class Appeals
{
    public function __construct(
        private readonly ScoreEvents $events,
        private readonly Complaints $complaints,
        private readonly PenaltyBills $bills,
        private readonly Reviews $reviews,
    ) {}

    public function create(int $sid, int $companyId, int $userId, array $in): object
    {
        $type = (string) ($in['target_type'] ?? '');
        $tid = (string) ($in['target_id'] ?? '');
        $reason = trim((string) ($in['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw PartnerException::validation(['reason' => ['申诉理由 1–1000 字']]);
        }
        $now = S::now();
        $mid = null;
        $origin = null;
        $dueWd = 3;
        $after = null;
        switch ($type) {
            case 'SCORE_EVENT':
                $e = DB::table('ps_score_events')->where('id', (int) $tid)->where('subject_id', $sid)->first();
                if ($e === null) {
                    throw PartnerException::notFound('奖惩事件不存在');
                }
                if ($e->source_ref_type === 'complaint') {
                    throw PartnerException::validation(['target_type' => ['投诉带来的扣分请对「处罚单」申诉']]);
                }
                $this->window($e->appealable && $e->status === 'ACTIVE' && (float) $e->points < 0, $e->appeal_due_at);
                $mid = $e->membership_id ? (int) $e->membership_id : null;
                $origin = $e->created_by ? (int) $e->created_by : null;
                $after = fn () => $this->events->setStatus((int) $e->id, 'APPEALING');
                break;
            case 'PENALTY':
                $p = DB::table('ps_penalties')->where('penalty_no', $tid)->where('subject_id', $sid)->first();
                if ($p === null) {
                    throw PartnerException::notFound('处罚单不存在');
                }
                $this->window($p->status === 'PENDING_FINAL', $p->appeal_due_at);
                $mid = $p->membership_id ? (int) $p->membership_id : null;
                $origin = (int) (DB::table('ps_complaints')->where('complaint_no', $p->source_ref)->value('ruled_by') ?: $p->created_by);
                $dueWd = (int) $this->complaints->sla('review_wd');
                $after = function () use ($p) {
                    foreach (S::arr($p->score_event_ids) as $eid) {
                        $this->events->setStatus((int) $eid, 'APPEALING');
                    }
                    DB::table('ps_complaints')->where('complaint_no', $p->source_ref)->where('status', 'RULED')->update(['status' => 'APPEALING', 'updated_at' => now()]);
                    $this->complaints->log((string) $p->source_ref, '伙伴对处罚提出申诉', 'PARTNER', null, null);
                    $this->flagAppealing($p->membership_id ? (int) $p->membership_id : null, (int) $p->subject_id);
                };
                break;
            case 'PENALTY_BILL':
                $b = DB::table('ps_penalty_bills')->where('bill_no', $tid)->where('subject_id', $sid)->first();
                if ($b === null) {
                    throw PartnerException::notFound('违约账单不存在');
                }
                $this->window($b->status === 'FROZEN', $b->appeal_due_at);
                $mid = $b->membership_id ? (int) $b->membership_id : null;
                $origin = (int) $b->created_by;
                $dueWd = (int) $this->complaints->sla('review_wd');
                $after = fn () => $this->bills->markAppealing($b);
                break;
            case 'REVIEW':
                $r = DB::table('ps_reviews')->where('id', (int) $tid)->where('subject_id', $sid)->first();
                if ($r === null) {
                    throw PartnerException::notFound('评价不存在');
                }
                $this->window($r->status === 'PUBLISHED', S::parse($r->created_at)->addDays(30));
                $mid = $r->membership_id ? (int) $r->membership_id : null;
                $after = fn () => DB::table('ps_reviews')->where('id', $r->id)->update(['status' => 'APPEALING', 'updated_at' => now()]);
                break;
            case 'TAG':
                $t = DB::table('ps_partner_tags')->where('id', (int) $tid)->where('subject_id', $sid)->where('source', 'MANUAL')->first();
                if ($t === null) {
                    throw PartnerException::notFound('人工标签记录不存在');
                }
                $this->window(true, S::parse($t->revoked_at ?? $t->granted_at)?->addDays(15));
                $mid = $t->membership_id ? (int) $t->membership_id : null;
                $origin = $t->operator_id ? (int) $t->operator_id : null;
                $dueWd = 5;
                break;
            default:
                throw PartnerException::validation(['target_type' => ['不支持的申诉对象']]);
        }
        $no = S::no('AP');
        try {
            DB::transaction(function () use ($no, $sid, $mid, $companyId, $userId, $type, $tid, $reason, $in, $origin, $now, $dueWd, $after) {
                DB::table('ps_appeals')->insert([
                    'appeal_no' => $no, 'subject_id' => $sid, 'membership_id' => $mid, 'company_id' => $companyId ?: null, 'user_id' => $userId ?: null,
                    'target_type' => $type, 'target_id' => $tid, 'reason' => $reason, 'evidence' => S::json(array_values((array) ($in['evidence'] ?? []))),
                    'status' => 'PENDING', 'original_operator_id' => $origin, 'due_at' => S::addWorkdays($now, $dueWd), 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($after) {
                    $after();
                }
                S::registerFiles((array) ($in['evidence'] ?? []), $companyId ?: S::subjectCompany($sid), 'appeal', $no, null, $sid, $userId);
            });
        } catch (\Illuminate\Database\QueryException) {
            throw new PartnerException('ALREADY_APPEALED', '同一对象只能申诉一次', 409);
        }
        foreach (S::platformCompanies() as $pc) {
            app(Notifier::class)->todo('score.appeal', $pc, null, '伙伴申诉待复核：'.S::subjectName($sid), 'platform-manage_partner-complaints?tab=appeals&no='.$no, S::addWorkdays($now, $dueWd)->format('Y-m-d H:i:s'), 'score:appeal:'.$no);
        }

        return DB::table('ps_appeals')->where('appeal_no', $no)->first();
    }

    private function window(bool $stateOk, mixed $due): void
    {
        if (! $stateOk) {
            throw PartnerException::stateConflict('NOT_APPEALABLE', [], '这个对象当前不能申诉');
        }
        $d = $due instanceof \Carbon\CarbonImmutable ? $due : S::parse($due);
        if ($d !== null && $d < S::now()) {
            throw new PartnerException('APPEAL_WINDOW_CLOSED', '已过申诉期限', 409);
        }
    }

    private function flagAppealing(?int $mid, int $sid): void
    {
        $mids = $mid ? [$mid] : DB::table('pt_memberships')->where('subject_id', $sid)->whereIn('status', ScoreEngine::LIVE)->pluck('id')->map(fn ($x) => (int) $x)->all();
        foreach ($mids as $id) {
            app(PartnerLifecycle::class)->setFlag($id, 'PENALTY_APPEALING', true, '处罚申诉中');
        }
    }

    /** 复核：UPHELD = 申诉成立（撤销 / 隐藏 / 恢复），REJECTED = 维持 */
    public function decide(string $no, int $userId, string $result, ?string $note): object
    {
        $a = DB::table('ps_appeals')->where('appeal_no', $no)->first();
        if ($a === null) {
            throw PartnerException::notFound('申诉不存在');
        }
        if ($a->status !== 'PENDING') {
            throw PartnerException::stateConflict((string) $a->status, ['PENDING']);
        }
        if (! in_array($result, ['UPHELD', 'REJECTED'], true)) {
            throw PartnerException::validation(['result' => ['结果只能是 UPHELD / REJECTED']]);
        }
        // 原处理人为空 / 0 = 系统作出的处理
        \App\Modules\Core\Services\DualReview::assertTwoPeople((int) $a->original_operator_id, $userId, (int) $a->original_operator_id === 0);
        $upheld = $result === 'UPHELD';
        $why = (string) ($note ?? '');
        switch ($a->target_type) {
            case 'SCORE_EVENT':
                $upheld ? $this->events->revoke((int) $a->target_id, '申诉成立：'.$why, $userId) : $this->events->setStatus((int) $a->target_id, 'ACTIVE');
                break;
            case 'PENALTY':
                $p = DB::table('ps_penalties')->where('penalty_no', $a->target_id)->first();
                if ($p) {
                    // 先把申诉单标为已决，clearAppealingFlag 才看得到「没有在途申诉」
                    DB::table('ps_appeals')->where('id', $a->id)->update(['status' => $result, 'reviewer_id' => $userId, 'result_note' => $note, 'decided_at' => now(), 'updated_at' => now()]);
                    $upheld ? $this->complaints->revokePenalty($p, $userId, $why) : $this->complaints->finalizePenalty($p, $userId);
                }
                break;
            case 'PENALTY_BILL':
                $b = DB::table('ps_penalty_bills')->where('bill_no', $a->target_id)->first();
                if ($b && (int) $b->reviewed_by > 0) {
                    \App\Modules\Core\Services\DualReview::assertTwoPeople((int) $b->reviewed_by, $userId);
                }
                DB::table('ps_appeals')->where('id', $a->id)->update(['status' => $result, 'reviewer_id' => $userId, 'result_note' => $note, 'decided_at' => now(), 'updated_at' => now()]);
                if ($b && $b->status === 'APPEALING') {
                    $upheld ? $this->bills->doCancel($b, $userId, '申诉成立：'.$why) : $this->bills->executeOrDefer((string) $b->bill_no, $userId);
                }
                break;
            case 'REVIEW':
                $upheld ? $this->reviews->setHidden((int) $a->target_id, true, '申诉成立：'.$why)
                    : DB::table('ps_reviews')->where('id', (int) $a->target_id)->update(['status' => 'PUBLISHED', 'updated_at' => now()]);
                break;
            case 'TAG':
                if ($upheld) {
                    DB::table('ps_partner_tags')->where('id', (int) $a->target_id)->where('status', 'REVOKED')->update(['status' => 'ACTIVE', 'revoked_at' => null, 'revoked_reason' => null, 'updated_at' => now()]);
                }
                break;
        }
        DB::table('ps_appeals')->where('id', $a->id)->update(['status' => $result, 'reviewer_id' => $userId, 'result_note' => $note, 'decided_at' => now(), 'updated_at' => now()]);
        app(Notifier::class)->resolveTodo('score:appeal:'.$no);
        app(ExitObligations::class)->sweep((int) $a->subject_id);
        app(Notifier::class)->notify('score.appeal_decided', app(Reviews::class)->partnerTo((int) $a->subject_id), ['title' => '申诉复核结果：'.($upheld ? '申诉成立' : '维持原处理'), 'content' => $why, 'link' => 'partner-center_score?tab=appeals', 'ref' => 'appeal:'.$no]);

        return DB::table('ps_appeals')->where('appeal_no', $no)->first();
    }

    public function view(object $a): array
    {
        $summary = match ($a->target_type) {
            'SCORE_EVENT' => (string) DB::table('ps_score_events')->where('id', (int) $a->target_id)->value('type_name'),
            'PENALTY' => '处罚单 '.$a->target_id,
            'PENALTY_BILL' => '违约账单 '.$a->target_id,
            'REVIEW' => '评价 #'.$a->target_id,
            'TAG' => '标签 '.(string) DB::table('ps_partner_tags')->where('id', (int) $a->target_id)->value('tag_code'),
            default => null,
        };

        return ['appeal_no' => $a->appeal_no, 'subject_id' => (int) $a->subject_id, 'partner_name' => S::subjectName((int) $a->subject_id),
            'membership_id' => $a->membership_id ? (int) $a->membership_id : null, 'target_type' => $a->target_type, 'target_id' => $a->target_id, 'target_summary' => $summary,
            'reason' => $a->reason, 'evidence' => S::arr($a->evidence), 'status' => $a->status, 'result_note' => $a->result_note,
            'reviewer_id' => $a->reviewer_id ? (int) $a->reviewer_id : null, 'original_operator_id' => $a->original_operator_id ? (int) $a->original_operator_id : null,
            'due_at' => S::iso($a->due_at), 'decided_at' => S::iso($a->decided_at), 'created_at' => S::iso($a->created_at)];
    }
}
