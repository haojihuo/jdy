<?php

namespace App\Billing\Market;

use App\Billing\AlertService;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴欠款与四级追偿（M2 §5.5；product/15 MH6）。欠款只来自「本期合计 ≤ 0」（退款冲回比货款多）和平台手工登记。
 *
 *   ① NETTING            抵减后续各期货款（出结算单时自动抵，最长 debt_netting_cycles 期，默认 2）
 *   ② DEPOSIT_DUE        抵了 2 期仍不够、且欠款已满 30 天：平台发起「扣保证金」（双人，settlement_ops DEPOSIT_DEDUCT），
 *                        记账 借 伙伴保证金 贷 应付伙伴货款
 *   ③ RECEIVABLE_ISSUED  保证金扣过（或没有保证金）仍不够：出「应付平台款」反向结算单（direction=RECEIVABLE），伙伴对公付款，宽限 15 天；
 *                        平台确认收款也是双人（RECEIVABLE_RECEIVED）
 *   ④ OVERDUE            宽限期过了还没付：投 partner 事件 billing.partner_debt.overdue（partner-service 打 ARREARS 标）；结清后投 cleared
 *   ⑤ PENALTY_ISSUED     （逾期后）平台双人「转违约账单」（settlement_ops DEBT_TO_PENALTY）：按剩余欠款建 partner 违约账单
 *                        （PenaltyService，冻结 → 申诉 → 执行，ref_type = partner_debt），欠款就此结转，不再重复追
 * 跳级一律 409 STATE_CONFLICT（先扣保证金才能出反向结算单，没到期限不能扣保证金，没逾期不能转违约账单）。
 * 退款冲回产生的欠款是「货款返还」，不是罚款。
 * K5 先行赔付追偿（source = COMPENSATION，14 §0 第 5 点）：market 赔付买家后登记一笔欠款，按同一条路走：
 *   后两期结算抵减 → 扣保证金 → 记欠款（应付平台款）→ 违约账单。
 */
class DebtService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly MarketOutbox $outbox,
        private readonly AlertService $alerts,
    ) {}

    public static function remaining(object $d): int
    {
        return max(0, (int) $d->amount_cents - (int) $d->recovered_cents);
    }

    /**
     * K5 先行赔付追偿：登记一笔 COMPENSATION 欠款（幂等键 = market 的赔付幂等键）。返回 [欠款, 是否重放]。
     *
     * @param  array<string, mixed>  $in  partner_subject_id、partner_company_id?、amount_cents、compensation_no、idempotency_key、reason?
     * @return array{0: object, 1: bool}
     */
    public function openCompensation(array $in): array
    {
        $idem = 'comp:'.(string) $in['idempotency_key'];
        $subject = (int) ($in['partner_subject_id'] ?? 0);
        $amount = (int) ($in['amount_cents'] ?? 0);
        $check = function (object $d) use ($subject, $amount): array {
            if ((int) $d->partner_subject_id !== $subject || (int) $d->amount_cents !== $amount) {
                throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经登记过另一笔追偿', ['debt_no' => $d->debt_no]);
            }

            return [$d, true];
        };
        if (($d = DB::table('partner_debts')->where('idempotency_key', $idem)->first()) !== null) {
            return $check($d);
        }
        if ($subject <= 0 || $amount <= 0) {
            throw BillingException::invalid('INVALID_COMPENSATION', '要给伙伴主体和大于 0 的追偿金额');
        }
        $company = isset($in['partner_company_id']) && (int) $in['partner_company_id'] > 0 ? (int) $in['partner_company_id']
            : DB::table('settlement_partners')->where('partner_subject_id', $subject)->value('partner_company_id');
        try {
            $d = DB::transaction(function () use ($in, $idem, $subject, $amount, $company) {
                $d = $this->open($subject, $company !== null ? (int) $company : null, $amount, 'COMPENSATION', null,
                    '先行赔付追偿 '.($in['compensation_no'] ?? '').' '.($in['reason'] ?? ''));
                DB::table('partner_debts')->where('id', $d->id)->update([
                    'idempotency_key' => mb_substr($idem, 0, 128), 'ref_no' => isset($in['compensation_no']) ? mb_substr((string) $in['compensation_no'], 0, 64) : null,
                ]);
                // 伙伴档案（出单锁、企业号）
                app(SettlementService::class)->touchPartner($subject, $company !== null ? (int) $company : null, null);

                return DB::table('partner_debts')->where('id', $d->id)->first();
            });
        } catch (QueryException $e) {
            $again = DB::table('partner_debts')->where('idempotency_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return $check($again);
        }

        return [$d, false];
    }

    /** ⑤ 发起转违约账单（双人的第一步）：只能在 OVERDUE 阶段 */
    public function requestPenalty(int $debtId, int $operator, ?string $note, StatementService $ops): array
    {
        $d = DB::table('partner_debts')->where('id', $debtId)->first() ?? throw BillingException::notFound('欠款不存在');
        if ($d->stage !== 'OVERDUE') {
            throw BillingException::conflict('STATE_CONFLICT', '只有逾期的应付平台款才能转违约账单（先抵结算、扣保证金、出反向结算单）', ['state' => $d->stage, 'allowed' => ['OVERDUE']]);
        }
        if (empty($d->partner_company_id)) {
            throw BillingException::conflict('PARTNER_COMPANY_UNKNOWN', '不知道这个伙伴的企业号，无法建违约账单');
        }

        return $ops->createOp('DEBT_TO_PENALTY', 'debt', (int) $d->id, self::remaining($d), [], $operator, $note);
    }

    /** ⑤ 审批通过后：按剩余欠款建违约账单（发起人 / 审批人即违约账单的双人），欠款结转（调用方在事务里） */
    public function executePenalty(object $op, int $reviewer): void
    {
        $d = DB::table('partner_debts')->where('id', $op->target_id)->lockForUpdate()->first();
        if ($d === null || $d->stage !== 'OVERDUE') {
            throw BillingException::conflict('STATE_CONFLICT', '欠款已不在逾期阶段', ['state' => $d?->stage, 'allowed' => ['OVERDUE']]);
        }
        $left = self::remaining($d);
        // 第几次转（违约账单撤销后欠款恢复，可以再转一次）
        $n = DB::table('partner_debt_applications')->where('debt_id', $d->id)->where('kind', 'PENALTY')->count();
        $order = app(\App\Billing\Partner\PenaltyService::class)->create([
            'company_id' => (int) $d->partner_company_id, 'amount_cents' => $left, 'idempotency_key' => 'debt-penalty:'.$d->debt_no.($n > 0 ? ':'.($n + 1) : ''),
            'operator_id' => (int) $op->requested_by, 'approver_id' => $reviewer, 'sub_type' => 'DEBT',
            'reason' => mb_substr('应付平台款逾期未付（'.$d->debt_no.($d->source === 'COMPENSATION' ? '，先行赔付追偿' : '').'）', 0, 200),
            'ref_type' => 'partner_debt', 'ref_id' => $d->debt_no,
        ], 'billing-service');
        DB::table('partner_debt_applications')->insert([
            'debt_id' => $d->id, 'kind' => 'PENALTY', 'amount_cents' => $left, 'statement_id' => null,
            'op_no' => $op->op_no, 'txn_no' => null, 'created_at' => now(),
        ]);
        DB::table('partner_debts')->where('id', $d->id)->update([
            'recovered_cents' => (int) $d->amount_cents, 'stage' => 'PENALTY_ISSUED', 'penalty_no' => $order->order_no, 'updated_at' => now(),
        ]);
        if ($d->receivable_statement_id !== null) {
            DB::table('partner_statements')->where('id', $d->receivable_statement_id)->whereIn('status', ['RECEIVABLE_ISSUED', 'OVERDUE'])
                ->update(['status' => 'CONVERTED', 'closed_at' => now(), 'updated_at' => now()]);
        }
        $this->event('billing.partner_debt.to_penalty', $d, ['penalty_order_no' => $order->order_no, 'penalty_cents' => $left], ':'.$order->order_no);
    }

    /**
     * 违约账单撤销（申诉期内 cancel）或执行后退回（reverse）时调用（PenaltyService 事务内）：如果这张账单是「转违约账单」转来的，
     * 对应欠款恢复为待追（OVERDUE，反向结算单回到 OVERDUE），回收额扣回转账单时记的那笔，可以再收款或再转违约账单。
     */
    public function restoreFromPenalty(object $penaltyOrder, string $how, string $reason): void
    {
        if (($penaltyOrder->ref_type ?? null) !== 'partner_debt' || empty($penaltyOrder->ref_id)) {
            return;
        }
        $d = DB::table('partner_debts')->where('debt_no', $penaltyOrder->ref_id)->lockForUpdate()->first();
        if ($d === null || $d->stage !== 'PENALTY_ISSUED' || $d->penalty_no !== $penaltyOrder->order_no) {
            return;
        }
        $amt = (int) DB::table('partner_debt_applications')->where('debt_id', $d->id)->where('kind', 'PENALTY')->orderByDesc('id')->value('amount_cents');
        DB::table('partner_debt_applications')->insert([
            'debt_id' => $d->id, 'kind' => 'PENALTY_VOID', 'amount_cents' => -$amt, 'statement_id' => null,
            'op_no' => null, 'txn_no' => null, 'created_at' => now(),
        ]);
        DB::table('partner_debts')->where('id', $d->id)->update([
            'recovered_cents' => max(0, (int) $d->recovered_cents - $amt), 'stage' => 'OVERDUE', 'penalty_no' => null,
            'note' => mb_substr('违约账单 '.$penaltyOrder->order_no.' 已'.($how === 'CANCELLED' ? '撤销' : '退回').'，欠款恢复待追：'.$reason, 0, 255),
            'updated_at' => now(),
        ]);
        if ($d->receivable_statement_id !== null) {
            DB::table('partner_statements')->where('id', $d->receivable_statement_id)->where('status', 'CONVERTED')
                ->update(['status' => 'OVERDUE', 'closed_at' => null, 'updated_at' => now()]);
        }
        $this->event('billing.partner_debt.penalty_voided', $d, ['penalty_order_no' => $penaltyOrder->order_no, 'how' => $how, 'restored_cents' => $amt], ':'.$penaltyOrder->order_no);
    }

    /** 新欠款（调用方在事务里） */
    public function open(int $subject, ?int $companyId, int $amount, string $source, ?int $originStatementId, ?string $note = null): object
    {
        $no = Ids::make('DB');
        DB::table('partner_debts')->insert([
            'debt_no' => $no, 'partner_subject_id' => $subject, 'partner_company_id' => $companyId, 'source' => $source,
            'amount_cents' => $amount, 'stage' => 'NETTING', 'origin_statement_id' => $originStatementId,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('partner_debts')->where('debt_no', $no)->first();
    }

    /**
     * 出结算单时用货款抵欠款（调用方在事务里、已锁伙伴档案）。只抵 NETTING / DEPOSIT_DUE 阶段的（已出反向结算单的等伙伴付款）。
     * 返回抵掉的金额。
     */
    public function net(int $subject, int $available, int $statementId): int
    {
        $used = 0;
        $debts = DB::table('partner_debts')->where('partner_subject_id', $subject)->whereIn('stage', ['NETTING', 'DEPOSIT_DUE'])
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($debts as $d) {
            if ($available - $used <= 0) {
                break;
            }
            $take = min(self::remaining($d), $available - $used);
            if ($take <= 0) {
                continue;
            }
            $this->apply($d, $take, 'NETTING', $statementId, null, null);
            $used += $take;
        }

        return $used;
    }

    /** 过了一个结算周期：没还清的 NETTING 欠款记一次「已抵期数」（同一周期只记一次） */
    public function tickCycle(int $subject, string $cycleCode): void
    {
        foreach (DB::table('partner_debts')->where('partner_subject_id', $subject)->where('stage', 'NETTING')->get() as $d) {
            if ($d->last_cycle_code === $cycleCode) {
                continue;
            }
            // 欠款在本周期才产生的不算一期
            if ($d->origin_statement_id !== null && DB::table('partner_statements')->where('id', $d->origin_statement_id)->value('cycle_code') === $cycleCode) {
                continue;
            }
            DB::table('partner_debts')->where('id', $d->id)->update([
                'netting_cycles' => (int) $d->netting_cycles + 1, 'last_cycle_code' => $cycleCode, 'updated_at' => now(),
            ]);
        }
    }

    /** 记一次回收（调用方在事务里）；还清了就 CLEARED，逾期后结清投 cleared 事件 */
    private function apply(object $d, int $amount, string $kind, ?int $statementId, ?string $opNo, ?string $txnNo): void
    {
        DB::table('partner_debt_applications')->insert([
            'debt_id' => $d->id, 'kind' => $kind, 'amount_cents' => $amount, 'statement_id' => $statementId,
            'op_no' => $opNo, 'txn_no' => $txnNo, 'created_at' => now(),
        ]);
        $recovered = (int) $d->recovered_cents + $amount;
        $upd = ['recovered_cents' => $recovered, 'updated_at' => now()];
        if ($recovered >= (int) $d->amount_cents) {
            $upd += ['stage' => 'CLEARED', 'cleared_at' => now()];
            if ($d->stage === 'OVERDUE') {
                $this->event('billing.partner_debt.cleared', $d, ['cleared_at' => now()->toIso8601String()]);
            }
        }
        DB::table('partner_debts')->where('id', $d->id)->update($upd);
    }

    /** 每天：抵够期数且满天数的 NETTING → DEPOSIT_DUE；反向结算单过了宽限期 → OVERDUE + 事件。返回 [escalated, overdue] */
    public function sweep(): array
    {
        $cycles = (int) config('billing.settlement.debt_netting_cycles');
        $days = (int) config('billing.settlement.debt_deposit_after_days');
        $esc = 0;
        foreach (DB::table('partner_debts')->where('stage', 'NETTING')->where('netting_cycles', '>=', $cycles)
            ->where('created_at', '<=', now()->subDays($days))->get() as $d) {
            if (self::remaining($d) <= 0) {
                continue;
            }
            $n = DB::table('partner_debts')->where('id', $d->id)->where('stage', 'NETTING')->update(['stage' => 'DEPOSIT_DUE', 'updated_at' => now()]);
            if ($n > 0) {
                $esc++;
                $this->alerts->raise(null, 'WARN', 'PARTNER_DEBT_DEPOSIT_DUE', '伙伴欠款已到扣保证金阶段：'.$d->debt_no,
                    '已抵 '.$d->netting_cycles.' 期仍未还清，请发起扣保证金（双人）。', ['debt_no' => $d->debt_no, 'partner_subject_id' => (int) $d->partner_subject_id,
                        'remaining_cents' => self::remaining($d)], 'partner-debt-deposit:'.$d->debt_no);
            }
        }
        $overdue = 0;
        foreach (DB::table('partner_debts')->where('stage', 'RECEIVABLE_ISSUED')->where('due_at', '<', now())->get() as $d) {
            $n = DB::transaction(function () use ($d) {
                $n = DB::table('partner_debts')->where('id', $d->id)->where('stage', 'RECEIVABLE_ISSUED')->update(['stage' => 'OVERDUE', 'overdue_at' => now(), 'updated_at' => now()]);
                if ($n > 0) {
                    DB::table('partner_statements')->where('id', $d->receivable_statement_id)->where('status', 'RECEIVABLE_ISSUED')->update(['status' => 'OVERDUE', 'updated_at' => now()]);
                    $this->event('billing.partner_debt.overdue', $d, ['due_at' => Carbon::parse($d->due_at)->toIso8601String()]);
                }

                return $n;
            });
            if ($n > 0) {
                $overdue++;
                $this->outbox->flush('debt:'.$d->debt_no);
            }
        }

        return [$esc, $overdue];
    }

    /** 投 partner 事件（调用方在事务里） */
    private function event(string $type, object $d, array $extra = [], string $keySuffix = ''): void
    {
        $fresh = DB::table('partner_debts')->where('id', $d->id)->first() ?? $d;
        $this->outbox->enqueue(MarketOutbox::PARTNER_EVENT, 'debt:'.$d->debt_no, [
            'event_key' => $type.':'.$d->debt_no.$keySuffix,
            'event_uid' => $type.':'.$d->debt_no.$keySuffix,
            'type' => $type,
            'occurred_at' => now()->toIso8601String(),
            'payload' => [
                'partner_subject_id' => (int) $d->partner_subject_id, 'company_id' => $d->partner_company_id !== null ? (int) $d->partner_company_id : null,
                'debt_no' => $d->debt_no, 'source' => $d->source, 'amount_cents' => (int) $d->amount_cents,
                'remaining_cents' => self::remaining($fresh), 'stage' => $fresh->stage,
            ] + $extra,
        ]);
    }

    // ---------------- 平台操作 ----------------

    /** ② 发起扣保证金（双人的第一步）：只能在 DEPOSIT_DUE 阶段 */
    public function requestDeposit(int $debtId, int $operator, ?string $note, StatementService $ops): array
    {
        $d = DB::table('partner_debts')->where('id', $debtId)->first() ?? throw BillingException::notFound('欠款不存在');
        if ($d->stage !== 'DEPOSIT_DUE') {
            throw BillingException::conflict('STATE_CONFLICT', '只有到了扣保证金阶段的欠款才能扣保证金（先抵后续 2 期、满 30 天）', ['state' => $d->stage, 'allowed' => ['DEPOSIT_DUE']]);
        }
        if (empty($d->partner_company_id)) {
            throw BillingException::conflict('PARTNER_COMPANY_UNKNOWN', '不知道这个伙伴的企业号，无法扣保证金');
        }

        return $ops->createOp('DEPOSIT_DEDUCT', 'debt', (int) $d->id, self::remaining($d), [], $operator, $note);
    }

    /** ② 审批通过后执行扣保证金（调用方在事务里，op 已锁） */
    public function executeDeposit(object $op, int $reviewer): ?string
    {
        $d = DB::table('partner_debts')->where('id', $op->target_id)->lockForUpdate()->first();
        if ($d === null || $d->stage !== 'DEPOSIT_DUE') {
            throw BillingException::conflict('STATE_CONFLICT', '欠款已不在扣保证金阶段', ['state' => $d?->stage, 'allowed' => ['DEPOSIT_DUE']]);
        }
        $code = (string) config('billing.settlement.deposit_wallet_code');
        $cid = (int) $d->partner_company_id;
        $this->wallets->lock($cid);
        $w = $this->wallets->lockTyped($cid, $code);
        $take = min(self::remaining($d), (int) $w->available_cents, (int) $op->amount_cents);
        $txn = null;
        if ($take > 0) {
            $txn = $this->wallets->post($cid, 'SETTLE_DEBT_DEDUCT', $d->debt_no, 'settle-debt-deduct:'.$op->op_no, [
                [Accounts::TYPED_AVAILABLE, 'D', $take, $code],
                [Accounts::PARTNER_PAYABLE, 'C', $take],
            ], '欠款扣保证金 '.$d->debt_no, $reviewer)['txn_no'];
            $this->apply($d, $take, 'DEPOSIT', null, $op->op_no, $txn);
        }
        DB::table('partner_debts')->where('id', $d->id)->update([
            'deposit_attempted' => true, 'deposit_deducted_cents' => (int) $d->deposit_deducted_cents + $take, 'updated_at' => now(),
        ]);
        DB::table('settlement_ops')->where('id', $op->id)->update(['amount_cents' => $take]);

        return $txn;
    }

    /** ③ 出应付平台款（反向结算单）：要先扣过保证金（或保证金为 0） */
    public function issueReceivable(int $debtId, int $operator): object
    {
        return DB::transaction(function () use ($debtId, $operator) {
            $d = DB::table('partner_debts')->where('id', $debtId)->lockForUpdate()->first() ?? throw BillingException::notFound('欠款不存在');
            if ($d->stage !== 'DEPOSIT_DUE') {
                throw BillingException::conflict('STATE_CONFLICT', '只有扣保证金阶段之后的欠款才能出反向结算单', ['state' => $d->stage, 'allowed' => ['DEPOSIT_DUE']]);
            }
            $code = (string) config('billing.settlement.deposit_wallet_code');
            $deposit = $d->partner_company_id ? (int) (DB::table('typed_wallets')->where('company_id', $d->partner_company_id)->where('wallet_code', $code)->value('available_cents') ?? 0) : 0;
            if (! $d->deposit_attempted && $deposit > 0) {
                throw BillingException::conflict('DEPOSIT_FIRST', '伙伴还有保证金，请先发起扣保证金', ['deposit_cents' => $deposit]);
            }
            $left = self::remaining($d);
            if ($left <= 0) {
                throw BillingException::conflict('STATE_CONFLICT', '欠款已还清', ['state' => 'CLEARED', 'allowed' => []]);
            }
            $due = now()->addDays((int) config('billing.settlement.receivable_grace_days'));
            $no = Ids::make('ST');
            DB::table('partner_statements')->insert([
                'statement_no' => $no, 'partner_subject_id' => $d->partner_subject_id, 'partner_company_id' => $d->partner_company_id,
                'cycle_code' => 'R'.$d->debt_no, 'statement_kind' => 'RECEIVABLE', 'direction' => 'RECEIVABLE', 'status' => 'RECEIVABLE_ISSUED',
                'items_cents' => -$left, 'payable_cents' => $left, 'due_at' => $due, 'debt_id' => $d->id, 'reviewed_by' => $operator,
                'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $sid = (int) DB::table('partner_statements')->where('statement_no', $no)->value('id');
            DB::table('partner_debts')->where('id', $d->id)->update([
                'stage' => 'RECEIVABLE_ISSUED', 'receivable_statement_id' => $sid, 'due_at' => $due, 'updated_at' => now(),
            ]);

            return DB::table('partner_statements')->where('id', $sid)->first();
        });
    }

    /** ③ 平台确认收到伙伴对公付款（双人审批通过后执行，调用方在事务里） */
    public function executeReceivable(object $op, int $reviewer): void
    {
        $st = DB::table('partner_statements')->where('id', $op->target_id)->lockForUpdate()->first();
        if ($st === null || ! in_array($st->status, ['RECEIVABLE_ISSUED', 'OVERDUE'], true)) {
            throw BillingException::conflict('STATE_CONFLICT', '反向结算单状态不对', ['state' => $st?->status, 'allowed' => ['RECEIVABLE_ISSUED', 'OVERDUE']]);
        }
        $d = DB::table('partner_debts')->where('id', $st->debt_id)->lockForUpdate()->first();
        $amount = min((int) $op->amount_cents, self::remaining($d));
        if ($amount > 0) {
            $this->apply($d, $amount, 'RECEIVABLE', (int) $st->id, $op->op_no, null);
        }
        $paid = (int) $st->paid_cents + $amount;
        $payload = json_decode((string) $op->payload, true) ?: [];
        $done = $paid >= (int) $st->payable_cents;
        DB::table('partner_statements')->where('id', $st->id)->update([
            'paid_cents' => $paid, 'status' => $done ? 'PAID' : $st->status, 'paid_at' => $done ? now() : null,
            'bank_serial_no' => $payload['bank_serial_no'] ?? $st->bank_serial_no, 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(object $d): array
    {
        return [
            'id' => (int) $d->id, 'debt_no' => $d->debt_no, 'partner_subject_id' => (int) $d->partner_subject_id,
            'partner_company_id' => $d->partner_company_id !== null ? (int) $d->partner_company_id : null, 'source' => $d->source,
            'amount_cents' => (int) $d->amount_cents, 'recovered_cents' => (int) $d->recovered_cents, 'remaining_cents' => self::remaining($d),
            'stage' => $d->stage, 'netting_cycles' => (int) $d->netting_cycles, 'deposit_attempted' => (bool) $d->deposit_attempted,
            'deposit_deducted_cents' => (int) $d->deposit_deducted_cents,
            'ref_no' => $d->ref_no ?? null, 'penalty_no' => $d->penalty_no ?? null,
            'receivable_statement_id' => $d->receivable_statement_id !== null ? (int) $d->receivable_statement_id : null,
            'due_at' => $d->due_at ? Carbon::parse($d->due_at)->toIso8601String() : null,
            'overdue_at' => $d->overdue_at ? Carbon::parse($d->overdue_at)->toIso8601String() : null,
            'cleared_at' => $d->cleared_at ? Carbon::parse($d->cleared_at)->toIso8601String() : null,
            'created_at' => Carbon::parse($d->created_at)->toIso8601String(), 'note' => $d->note,
        ];
    }
}
