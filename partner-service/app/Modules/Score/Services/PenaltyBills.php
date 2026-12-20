<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\DepositMonitor;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 违约账单（12 §7.2、Z5、契约 §5 H4）。
 *   平台发起（伙伴详情 / 投诉裁定）→ PENDING_REVIEW → 另一位管理员复核（发起人 ≠ 复核人，否则 DUAL_REVIEW_REQUIRED）
 *   → 调 billing POST /penalties（建单即冻结；operator_id = 发起人，approver_id = 复核人）→ FROZEN（申诉期，默认 7 天）
 *   → 期满或申诉驳回：POST /penalties/{no}/execute → EXECUTED（有待缴 → A 打 ARREARS 标记）→ 发 penalty.executed（可配置评分事件 PENALTY_BILL）
 *   → 撤销：发起撤销 → 另一人复核 → POST /penalties/{no}/cancel → CANCELLED（billing 解冻）
 *   → 已执行后撤销（Y，接 X1 的 billing POST /penalties/{no}/reverse）：平台双人单 PENALTY_REVERSE → 复核通过调 reverse → REVERSED
 *     （处罚申诉成立且账单已执行时由 Complaints::revokePenalty 自动发起；平台也可在账单上手工发起）
 * 双人复核统一用 DualReview::assertReviewers（两人不同；动钱的复核两人都在资金审核岗、复核人不是系统操作账号）。
 * 钱只在 billing；这里只存指令与状态。
 */
class PenaltyBills
{
    public const REF_TYPE = 'PARTNER_PENALTY';

    /** 未结状态（退出义务判断用；EXECUTED 且有欠款另算） */
    public const OPEN = ['PENDING_REVIEW', 'FROZEN', 'APPEALING', 'CANCEL_PENDING'];

    public function __construct(private readonly Settings $settings, private readonly BillingClient $billing) {}

    public function create(array $in, int $userId): object
    {
        $sid = (int) ($in['subject_id'] ?? 0);
        $s = DB::table('pt_subjects')->where('id', $sid)->first();
        $errors = [];
        if ($s === null) {
            $errors['subject_id'][] = '伙伴不存在';
        } elseif ($s->company_id === null) {
            $errors['subject_id'][] = '自然人主体没有企业账户，不能开违约账单（请走线下）';
        }
        $amount = (int) ($in['amount_cents'] ?? 0);
        if ($amount < 1 || $amount > 100000000000) {
            $errors['amount_cents'][] = '金额必须大于 0';
        }
        if (trim((string) ($in['violation_type'] ?? '')) === '') {
            $errors['violation_type'][] = '必须选择违约类型';
        }
        if (trim((string) ($in['description'] ?? '')) === '') {
            $errors['description'][] = '必须写明违约原因';
        }
        $flag = ($in['flag'] ?? null) ?: null;
        if ($flag !== null && ! in_array($flag, \App\Modules\Core\Services\Rules::FLAGS, true)) {
            $errors['flag'][] = '未知的限制标记';
        }
        $mid = ! empty($in['membership_id']) ? (int) $in['membership_id'] : null;
        if ($mid !== null && ! DB::table('pt_memberships')->where('id', $mid)->where('subject_id', $sid)->exists()) {
            $errors['membership_id'][] = '身份不属于该伙伴';
        }
        // 账单会带着投诉单号给伙伴看，所以只能关联已受理的投诉
        if (! empty($in['complaint_no']) && ! Complaints::partnerQuery($sid)->where('complaint_no', $in['complaint_no'])->exists()) {
            $errors['complaint_no'][] = '投诉单不存在、不属于该伙伴或还没有受理';
        }
        if ($errors !== []) {
            throw PartnerException::validation($errors);
        }
        DualReview::assertStaff($userId);
        $no = S::no('PB');
        DB::table('ps_penalty_bills')->insert([
            'bill_no' => $no, 'subject_id' => $sid, 'membership_id' => $mid, 'company_id' => $s->company_id, 'amount_cents' => $amount,
            'violation_type' => mb_substr((string) $in['violation_type'], 0, 32), 'description' => mb_substr((string) $in['description'], 0, 1000),
            'evidence' => S::json(array_values((array) ($in['evidence'] ?? []))), 'complaint_no' => $in['complaint_no'] ?? null,
            'score_points' => -abs((float) ($in['score_points'] ?? 0)), 'flag' => $flag, 'status' => 'PENDING_REVIEW', 'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // 账单证据共享给被罚企业（申诉时要看依据）
        S::registerFiles((array) ($in['evidence'] ?? []), S::requestCompany(), 'penalty_bill', $no, $s->company_id ? (int) $s->company_id : null, $sid, $userId);
        foreach (S::platformCompanies() as $pc) {
            app(Notifier::class)->todo('score.penalty_bill_review', $pc, null, '违约账单待复核：'.S::subjectName($sid).' '.number_format($amount / 100, 2).' 元', 'platform-manage_partner-complaints?tab=bills&no='.$no, null, 'score:bill:'.$no);
        }

        return $this->get($no);
    }

    public function get(string $no): object
    {
        $b = DB::table('ps_penalty_bills')->where('bill_no', $no)->first();
        if ($b === null) {
            throw PartnerException::notFound('违约账单不存在');
        }

        return $b;
    }

    /** 复核通过 → billing 建 PENALTY 单（冻结） */
    public function approve(string $no, int $userId, ?string $note): object
    {
        $b = $this->get($no);
        if ($b->status !== 'PENDING_REVIEW') {
            throw PartnerException::stateConflict((string) $b->status, ['PENDING_REVIEW']);
        }
        DualReview::assertReviewers((int) $b->created_by, $userId, true);
        $appealDays = (int) $this->settings->get('penalty_appeal_days', 7);
        $data = $this->billing->send('POST', '/penalties', (int) $b->company_id, [
            'company_id' => (int) $b->company_id, 'amount_cents' => (int) $b->amount_cents, 'idempotency_key' => 'partner-penalty:'.$no,
            'title' => '违约账单：'.$b->violation_type, 'reason' => mb_substr((string) $b->description, 0, 255), 'ref_type' => self::REF_TYPE, 'ref_id' => $no,
            'operator_id' => (int) $b->created_by, 'approver_id' => $userId, 'appeal_days' => $appealDays,
            'deduct_order' => array_values((array) $this->settings->get('penalty_deduct_order', ['CASH', 'DEPOSIT'])),
        ], $userId);
        $pen = (array) ($data['penalty'] ?? []);
        DB::table('ps_penalty_bills')->where('id', $b->id)->update([
            'status' => 'FROZEN', 'billing_no' => (string) ($data['order_no'] ?? ''), 'reviewed_by' => $userId, 'review_note' => $note,
            'frozen_cents' => (int) ($pen['frozen_cash_cents'] ?? 0) + (int) ($pen['frozen_typed_cents'] ?? 0),
            'arrears_cents' => (int) ($pen['arrears_cents'] ?? 0),
            'appeal_due_at' => S::parse($pen['appeal_ends_at'] ?? null) ?? S::now()->addDays($appealDays), 'updated_at' => now(),
        ]);
        app(Notifier::class)->resolveTodo('score:bill:'.$no);
        if ($b->flag) {
            foreach ($this->mids($b) as $mid) {
                app(PartnerLifecycle::class)->setFlag($mid, (string) $b->flag, true, '违约账单 '.$no.'：'.$b->violation_type, $userId);
            }
        }
        app(Notifier::class)->notify('score.penalty_bill', app(Reviews::class)->partnerTo((int) $b->subject_id), [
            'title' => '你有一张违约账单：'.number_format($b->amount_cents / 100, 2).' 元', 'content' => $b->description.'。申诉期 '.$appealDays.' 天内资金只冻结不扣划，可在「我的评分 → 处罚」里申诉。',
            'link' => 'partner-center_score?tab=penalties', 'ref' => 'bill:'.$no,
        ], ['inbox', 'sms']);

        return $this->get($no);
    }

    public function reject(string $no, int $userId, ?string $note): object
    {
        $b = $this->get($no);
        if ($b->status !== 'PENDING_REVIEW') {
            throw PartnerException::stateConflict((string) $b->status, ['PENDING_REVIEW']);
        }
        DualReview::assertNotSelf((int) $b->created_by, $userId);
        DB::table('ps_penalty_bills')->where('id', $b->id)->update(['status' => 'REJECTED', 'reviewed_by' => $userId, 'review_note' => $note, 'updated_at' => now()]);
        app(Notifier::class)->resolveTodo('score:bill:'.$no);

        return $this->get($no);
    }

    /** 申诉期满或申诉驳回：正式扣 */
    public function execute(string $no, ?int $operatorId = null): object
    {
        $b = $this->get($no);
        if (! in_array($b->status, ['FROZEN', 'APPEALING'], true)) {
            throw PartnerException::stateConflict((string) $b->status, ['FROZEN', 'APPEALING']);
        }
        $data = $this->billing->send('POST', '/penalties/'.rawurlencode((string) $b->billing_no).'/execute', (int) $b->company_id, ['operator_id' => $operatorId ?: (int) $b->reviewed_by], $operatorId ?: (int) $b->reviewed_by);
        $pen = (array) ($data['penalty'] ?? []);
        $arrears = (int) ($pen['arrears_cents'] ?? 0);
        DB::table('ps_penalty_bills')->where('id', $b->id)->update([
            'status' => 'EXECUTED', 'executed_at' => now(), 'arrears_cents' => $arrears,
            'deducted_cents' => max(0, (int) $b->amount_cents - $arrears), 'frozen_cents' => 0, 'updated_at' => now(),
        ]);
        foreach ($this->mids($b) as $mid) {
            if ($arrears > 0) {
                app(PartnerLifecycle::class)->setFlag($mid, 'ARREARS', true, '违约账单 '.$no.' 待缴 '.number_format($arrears / 100, 2).' 元', $operatorId);
            }
            $this->maybeClearAppealing($mid);
        }
        // Y：违约金可能从保证金扣（CASH→DEPOSIT），扣完立即重算缺口，不等每日 deposits 任务
        try {
            app(DepositMonitor::class)->checkSubject((int) $b->subject_id);
        } catch (\Throwable $e) {
            report($e);
        }
        // 可配置评分事件（12 §7.2）：事件类型 PENALTY_BILL 的分值；账单上另填的附带扣分直接按账单值写
        PartnerEvents::emit('penalty.executed', ['subject_id' => (int) $b->subject_id, 'membership_id' => $b->membership_id ? (int) $b->membership_id : null, 'bill_no' => $no, 'ref_type' => 'penalty_bill', 'ref_id' => $no, 'amount_cents' => (int) $b->amount_cents], 'penalty.executed:'.$no);
        if ((float) $b->score_points < 0) {
            $m = $b->membership_id ? DB::table('pt_memberships')->where('id', $b->membership_id)->first() : null;
            app(ScoreEvents::class)->record('bill_points:'.$no, (int) $b->subject_id, $m, 'VIOLATION_GENERAL', ['points' => (float) $b->score_points, 'ref_type' => 'penalty_bill', 'ref_id' => $no, 'reason' => '违约账单附带扣分：'.$b->violation_type]);
        }
        PartnerEvents::emit('partner.penalty.finalized', ['subject_id' => (int) $b->subject_id, 'bill_no' => $no, 'deposit_cents' => (int) $b->amount_cents, 'arrears_cents' => $arrears], 'partner.penalty.finalized:'.$no);
        if ($arrears === 0) {
            $this->resolveObligations($b);
        }

        return $this->get($no);
    }

    public function requestCancel(string $no, int $userId, string $reason): object
    {
        $b = $this->get($no);
        if (! in_array($b->status, ['FROZEN', 'APPEALING'], true)) {
            throw PartnerException::stateConflict((string) $b->status, ['FROZEN', 'APPEALING'], '只有冻结中（未执行）的账单能撤销；已执行的请走退款');
        }
        if (trim($reason) === '') {
            throw PartnerException::validation(['reason' => ['必须写撤销原因']]);
        }
        DualReview::assertStaff($userId);
        DB::table('ps_penalty_bills')->where('id', $b->id)->update(['status' => 'CANCEL_PENDING', 'prev_status' => $b->status, 'cancel_requested_by' => $userId, 'cancel_reason' => mb_substr($reason, 0, 500), 'updated_at' => now()]);
        foreach (S::platformCompanies() as $pc) {
            app(Notifier::class)->todo('score.penalty_bill_cancel', $pc, null, '违约账单撤销待复核：'.$no, 'platform-manage_partner-complaints?tab=bills&no='.$no, null, 'score:bill-cancel:'.$no);
        }

        return $this->get($no);
    }

    public function approveCancel(string $no, int $userId, ?string $note): object
    {
        $b = $this->get($no);
        if ($b->status !== 'CANCEL_PENDING') {
            throw PartnerException::stateConflict((string) $b->status, ['CANCEL_PENDING']);
        }
        DualReview::assertReviewers((int) $b->cancel_requested_by, $userId, true);
        $this->doCancel($b, $userId, (string) $b->cancel_reason);
        app(Notifier::class)->resolveTodo('score:bill-cancel:'.$no);

        return $this->get($no);
    }

    public function rejectCancel(string $no, int $userId, ?string $note): object
    {
        $b = $this->get($no);
        if ($b->status !== 'CANCEL_PENDING') {
            throw PartnerException::stateConflict((string) $b->status, ['CANCEL_PENDING']);
        }
        DualReview::assertNotSelf((int) $b->cancel_requested_by, $userId);
        DB::table('ps_penalty_bills')->where('id', $b->id)->update(['status' => $b->prev_status ?: 'FROZEN', 'cancel_reviewed_by' => $userId, 'review_note' => $note, 'updated_at' => now()]);
        app(Notifier::class)->resolveTodo('score:bill-cancel:'.$no);

        return $this->get($no);
    }

    /** 撤销（双人复核后，或申诉成立时由复核人执行） */
    public function doCancel(object $b, int $userId, string $reason): void
    {
        $this->billing->send('POST', '/penalties/'.rawurlencode((string) $b->billing_no).'/cancel', (int) $b->company_id, ['reason' => mb_substr($reason, 0, 255), 'operator_id' => $userId], $userId);
        DB::table('ps_penalty_bills')->where('id', $b->id)->update(['status' => 'CANCELLED', 'cancel_reviewed_by' => $userId, 'frozen_cents' => 0, 'arrears_cents' => 0, 'updated_at' => now()]);
        foreach ($this->mids($b) as $mid) {
            if ($b->flag) {
                app(PartnerLifecycle::class)->setFlag($mid, (string) $b->flag, false, '违约账单 '.$b->bill_no.' 已撤销', $userId);
            }
            $this->maybeClearAppealing($mid);
        }
        $this->resolveObligations($b);
        app(Notifier::class)->notify('score.penalty_bill_cancelled', app(Reviews::class)->partnerTo((int) $b->subject_id), ['title' => '违约账单已撤销', 'content' => '账单 '.$b->bill_no.' 已撤销，冻结资金已解冻。', 'link' => 'partner-center_score?tab=penalties', 'ref' => 'bill:'.$b->bill_no]);
    }

    /**
     * Y（R2 P2-9 的 E 侧）：已执行的账单发起「执行后撤销」——建平台双人单 PENALTY_REVERSE（同一账单同时只有一张待审）。
     * $userId > 0：该平台人员为发起人（须在资金审核岗），复核人必须是另一位；0：系统发起，复核人之外 billing 的 operator 用系统操作账号。
     */
    public function requestReverse(string $no, int $userId, string $reason): int
    {
        $b = $this->get($no);
        if ($b->status !== 'EXECUTED') {
            throw PartnerException::stateConflict((string) $b->status, ['EXECUTED'], '只有已执行的账单走执行后撤销；冻结中的请用撤销');
        }
        if (trim($reason) === '') {
            throw PartnerException::validation(['reason' => ['必须写撤销原因']]);
        }
        if ($userId > 0) {
            DualReview::assertStaff($userId);
        }
        if ($userId > 0 && ! DualReview::inReviewPost($userId)) {
            throw new PartnerException('REVIEWER_NOT_IN_POST', '资金类操作的发起人必须在「'.config('partner.dual_review_post').'」审核岗', 403);
        }
        if ($userId > 0) {
            DualReview::assertPostStaffed($userId); // 系统发起（申诉成立自动建单）不拦：单子先挂着，平台补齐岗位后再复核
        }
        $id = DualReview::system('PENALTY_REVERSE', 'penalty_bill', $no, ['bill_no' => $no, 'company_id' => (int) $b->company_id, 'billing_no' => (string) $b->billing_no, 'amount_cents' => (int) $b->amount_cents],
            '违约账单执行后撤销：'.$reason, $userId);
        foreach (S::platformCompanies() as $pc) {
            app(Notifier::class)->todo('score.penalty_bill_reverse', $pc, null, '违约账单执行后撤销待复核：'.$no, 'platform-manage_partner-reviews', null, 'score:bill-reverse:'.$no);
        }

        return $id;
    }

    /** PENALTY_REVERSE 执行器（DualReview 复核通过后）：调 billing reverse，本地记 REVERSED，摘标记，结待办 */
    public function reverse(string $no, int $requesterId, int $approverId, string $reason): array
    {
        $b = $this->get($no);
        if ($b->status === 'REVERSED') {
            return $this->view($b);
        }
        if ($b->status !== 'EXECUTED') {
            throw PartnerException::stateConflict((string) $b->status, ['EXECUTED']);
        }
        $operator = $requesterId > 0 ? $requesterId : (int) config('partner.system_operator_id', 1);
        DualReview::assertTwoPeople($operator, $approverId, $requesterId <= 0);
        $data = $this->billing->reversePenalty((int) $b->company_id, (string) $b->billing_no, $operator, $approverId, mb_substr($reason, 0, 255), 'pnrev:'.$b->billing_no);
        $this->markReversed($b, (array) ($data['penalty'] ?? []), $approverId);

        return $this->view($this->get($no)) + ['billing' => $data['penalty'] ?? null];
    }

    /** 本地落 REVERSED（执行器或 billing 回调 REVERSED 都会走到，幂等） */
    public function markReversed(object $b, array $pen = [], ?int $userId = null): void
    {
        $n = DB::table('ps_penalty_bills')->where('id', $b->id)->where('status', 'EXECUTED')->update(['status' => 'REVERSED', 'arrears_cents' => 0, 'frozen_cents' => 0, 'updated_at' => now()]);
        if ($n === 0) {
            return;
        }
        $otherArrears = DB::table('ps_penalty_bills')->where('subject_id', $b->subject_id)->where('status', 'EXECUTED')->where('arrears_cents', '>', 0)->exists();
        foreach ($this->mids($b) as $mid) {
            if ($b->flag) {
                app(PartnerLifecycle::class)->setFlag($mid, (string) $b->flag, false, '违约账单 '.$b->bill_no.' 已撤销退回', $userId);
            }
            if (! $otherArrears) {
                app(PartnerLifecycle::class)->setFlag($mid, 'ARREARS', false, '违约账单 '.$b->bill_no.' 已撤销退回', $userId);
            }
        }
        // 账单附带扣分一并作废
        foreach (DB::table('ps_score_events')->where('event_uid', 'bill_points:'.$b->bill_no)->pluck('id') as $eid) {
            app(ScoreEvents::class)->revoke((int) $eid, '违约账单已撤销退回', $userId);
        }
        foreach (['score:bill-manual:', 'score:bill-reverse:'] as $k) {
            app(Notifier::class)->resolveTodo($k.$b->bill_no);
        }
        try {
            app(DepositMonitor::class)->checkSubject((int) $b->subject_id); // 退回原钱包后保证金余额变了
        } catch (\Throwable $e) {
            report($e);
        }
        $this->resolveObligations($b);
        app(Notifier::class)->notify('score.penalty_bill_reversed', app(Reviews::class)->partnerTo((int) $b->subject_id), [
            'title' => '违约账单已撤销并退回', 'content' => '账单 '.$b->bill_no.' 已撤销，已扣款项按原路退回（现金退现金、保证金退回保证金），未缴部分不再追缴。',
            'link' => 'partner-center_score?tab=penalties', 'ref' => 'bill:'.$b->bill_no,
        ]);
    }

    /** billing 回调 REVERSED（billing.penalty_reversed）：本地还没落时补落 */
    public function onReversed(string $billingNo, array $pen = []): void
    {
        $b = $billingNo !== '' ? DB::table('ps_penalty_bills')->where('billing_no', $billingNo)->first() : null;
        if ($b !== null) {
            $this->markReversed($b, $pen);
        }
    }

    /** 伙伴申诉 */
    public function markAppealing(object $b): void
    {
        DB::table('ps_penalty_bills')->where('id', $b->id)->update(['status' => 'APPEALING', 'updated_at' => now()]);
        foreach ($this->mids($b) as $mid) {
            app(PartnerLifecycle::class)->setFlag($mid, 'PENALTY_APPEALING', true, '违约账单 '.$b->bill_no.' 申诉中');
        }
    }

    /**
     * 投诉裁定带出的账单：对应处罚单（ps_penalties.bill_no）还没终局（申诉期内或伙伴对处罚单的申诉在途）时不执行。
     * 原因：伙伴可以只对「处罚单」申诉而不对账单申诉；账单申诉期一到就扣款，之后处罚申诉成立，revokePenalty 只能撤销冻结中的账单，
     * 已执行的钱 billing 没有退款路径（R2 P2-9），等于申诉成立也退不了钱。所以账单的执行必须等处罚单终局。
     */
    public function heldByComplaintPenalty(object $b): bool
    {
        return DB::table('ps_penalties')->where('bill_no', $b->bill_no)->where('status', 'PENDING_FINAL')->exists();
    }

    /** 账单申诉被驳回：处罚单未终局就退回冻结中，等处罚单终局后由 executeDue 执行；否则立即执行 */
    public function executeOrDefer(string $no, ?int $operatorId = null): object
    {
        $b = $this->get($no);
        if (in_array($b->status, ['FROZEN', 'APPEALING'], true) && $this->heldByComplaintPenalty($b)) {
            DB::table('ps_penalty_bills')->where('id', $b->id)->where('status', $b->status)->update(['status' => 'FROZEN', 'updated_at' => now()]);
            foreach ($this->mids($b) as $mid) {
                $this->maybeClearAppealing($mid);
            }

            return $this->get($no);
        }

        return $this->execute($no, $operatorId);
    }

    /** 申诉期满自动执行（日程每 15 分钟） @return int */
    public function executeDue(): int
    {
        $n = 0;
        $due = DB::table('ps_penalty_bills')->where('status', 'FROZEN')->where('appeal_due_at', '<=', now())
            ->whereNotExists(fn ($q) => $q->from('ps_penalties')->whereColumn('ps_penalties.bill_no', 'ps_penalty_bills.bill_no')->where('ps_penalties.status', 'PENDING_FINAL'))
            ->orderBy('id')->limit(100)->pluck('bill_no');
        foreach ($due as $no) {
            try {
                $this->execute((string) $no);
                $n++;
            } catch (\Throwable $e) {
                report($e); // billing 暂时不可用：下次再试
            }
        }

        return $n;
    }

    /** billing 回调：待缴补齐 → 没有别的欠费账单就解除 ARREARS */
    public function onArrearsPaid(string $no): void
    {
        $b = DB::table('ps_penalty_bills')->where('bill_no', $no)->first();
        if ($b === null) {
            return;
        }
        DB::table('ps_penalty_bills')->where('id', $b->id)->update(['arrears_cents' => 0, 'deducted_cents' => (int) $b->amount_cents, 'updated_at' => now()]);
        $other = DB::table('ps_penalty_bills')->where('subject_id', $b->subject_id)->where('status', 'EXECUTED')->where('arrears_cents', '>', 0)->exists();
        if (! $other) {
            foreach ($this->mids($b) as $mid) {
                app(PartnerLifecycle::class)->setFlag($mid, 'ARREARS', false, '违约账单待缴已补齐');
            }
        }
        $this->resolveObligations($b);
    }

    /** 退出前登记未结的违约账单（A 的退出结算等它们结清） */
    public function registerExitObligations(int $mid, int $sid): void
    {
        app(ExitObligations::class)->register($mid, $sid);
    }

    private function resolveObligations(object $b): void
    {
        app(ExitObligations::class)->sweep((int) $b->subject_id);
    }

    private function maybeClearAppealing(int $mid): void
    {
        $sid = (int) DB::table('pt_memberships')->where('id', $mid)->value('subject_id');
        $still = DB::table('ps_penalty_bills')->where('subject_id', $sid)->where('status', 'APPEALING')->exists()
            || DB::table('ps_appeals')->where('subject_id', $sid)->where('status', 'PENDING')->whereIn('target_type', ['PENALTY', 'PENALTY_BILL'])->exists();
        if (! $still) {
            app(PartnerLifecycle::class)->setFlag($mid, 'PENALTY_APPEALING', false, '处罚申诉已结束');
        }
    }

    /** @return list<int> 账单作用的身份：指定身份，否则主体所有在世身份 */
    public function mids(object $b, bool $includeExiting = false): array
    {
        if ($b->membership_id) {
            return [(int) $b->membership_id];
        }

        return DB::table('pt_memberships')->where('subject_id', $b->subject_id)->whereIn('status', ScoreEngine::LIVE)->pluck('id')->map(fn ($x) => (int) $x)->all();
    }

    public function view(object $b): array
    {
        return [
            'bill_no' => $b->bill_no, 'subject_id' => (int) $b->subject_id, 'partner_name' => S::subjectName((int) $b->subject_id),
            'membership_id' => $b->membership_id ? (int) $b->membership_id : null, 'company_id' => $b->company_id ? (int) $b->company_id : null,
            'amount_cents' => (int) $b->amount_cents, 'violation_type' => $b->violation_type, 'description' => $b->description, 'evidence' => S::arr($b->evidence),
            'complaint_no' => $b->complaint_no, 'score_points' => (float) $b->score_points, 'flag' => $b->flag, 'status' => $b->status, 'billing_no' => $b->billing_no ?: null,
            'frozen_cents' => (int) $b->frozen_cents, 'deducted_cents' => (int) $b->deducted_cents, 'arrears_cents' => (int) $b->arrears_cents,
            'appeal_due_at' => S::iso($b->appeal_due_at), 'created_by' => (int) $b->created_by, 'reviewed_by' => $b->reviewed_by ? (int) $b->reviewed_by : null,
            'review_note' => $b->review_note, 'cancel_requested_by' => $b->cancel_requested_by ? (int) $b->cancel_requested_by : null, 'cancel_reason' => $b->cancel_reason,
            'created_at' => S::iso($b->created_at),
            // 投诉处罚单未终局，账单申诉期满也先不执行（见 heldByComplaintPenalty）
            'held_by_penalty' => in_array($b->status, ['FROZEN', 'APPEALING'], true) && $this->heldByComplaintPenalty($b),
        ];
    }
}
