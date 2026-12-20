<?php

namespace App\Billing\Market;

use App\Billing\Partner\TypedWalletService;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\Support\TwoPerson;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 结算单（product/15 MH6 / MH7 / MH10；M2 §5.1 第 5–9 步、§5.2）。
 *
 * 出单：按伙伴结算周期（K12：BILLING_SETTLEMENT_CYCLE_MODE=MONTHLY_ONLY 一律每月 5 日；BY_ENTITLEMENT 时半月 5/20 日、周结每周一）
 * 汇总 settle_due_at 已到（DUE）的明细；每伙伴每周期每种单一张（唯一键 伙伴 + 周期码 + 种类，重跑安全）。
 *   - 本期合计 < 起付额（默认 100 元）：不出单，滚入下期（settlement_partners.carried_cents，下期单上记 min_payout_carried_cents）；
 *   - 本期合计 > 0：先抵伙伴欠款（DebtService::net），剩下的是应付；应付 0 → NETTED；
 *   - 本期合计 ≤ 0：NETTED，不足部分记一笔欠款（direction=RECEIVABLE，见 DebtService 四级追偿）。
 *   - 撮合行（settle_mode=MARKETPLACE）单独出 COMMISSION_INVOICE 单；经销行出 PURCHASE_PAYABLE 单。
 *
 * 结算单状态（经销货款单）：
 *   GENERATED ─伙伴确认 / 3 个工作日逾期自动确认─► AWAITING_INVOICE（confirmed_at 留痕；M2 的 CONFIRMED 合并进这一步）
 *   GENERATED ─伙伴按行异议─► PARTIAL_DISPUTED（异议行剔出本单，走裁定）─确认 / 逾期─► AWAITING_INVOICE
 *   AWAITING_INVOICE ─伙伴上传采购发票─► INVOICE_SUBMITTED ─平台验票─► INVOICE_VERIFIED（驳回 → AWAITING_INVOICE）
 *   INVOICE_VERIFIED ─财务发起付款─► PAY_PENDING_APPROVAL ─另一人审批 + 录流水号─► PAID（驳回 → INVOICE_VERIFIED）─► CLOSED
 *   INVOICE_VERIFIED ─伙伴把全部应付抵销转预存款 / 保证金─► PAID
 * 不自动付款（05 §3.5）。双人：付款、扣保证金、调账、收到应付平台款都走 settlement_ops（发起人 ≠ 审批人，409 DUAL_REVIEW_REQUIRED）。
 */
class StatementService
{
    public function __construct(
        private readonly DebtService $debts,
        private readonly SettlementService $items,
        private readonly WalletService $wallets,
        private readonly TypedWalletService $typed,
        private readonly MarketOutbox $outbox,
    ) {}

    // ---------------- 周期 ----------------

    public function cycleFor(int $subject): string
    {
        if ((string) config('billing.settlement.cycle_mode') !== 'BY_ENTITLEMENT') {
            return 'MONTHLY';
        }

        return (string) (DB::table('settlement_partners')->where('partner_subject_id', $subject)->value('settlement_cycle') ?: 'MONTHLY');
    }

    public static function isCycleDay(string $cycle, Carbon $d): bool
    {
        return match ($cycle) {
            'SEMI_MONTHLY' => in_array((int) $d->day, [5, 20], true),
            'WEEKLY' => $d->isMonday(),
            default => (int) $d->day === 5,
        };
    }

    public static function cycleCode(string $cycle, Carbon $d): string
    {
        return match ($cycle) {
            'SEMI_MONTHLY' => 'S'.$d->format('Ym').((int) $d->day >= 20 ? 'B' : 'A'),
            'WEEKLY' => 'W'.$d->format('o').'-'.$d->format('W'),
            default => 'M'.$d->format('Ym'),
        };
    }

    public static function addWorkdays(Carbon $from, int $days): Carbon
    {
        $d = $from->copy();
        while ($days > 0) {
            $d->addDay();
            if (! $d->isWeekend()) {
                $days--;
            }
        }

        return $d;
    }

    // ---------------- 出单 ----------------

    /**
     * 出单（billing:settlement 每天调；平台「生成复核」可指定伙伴、强制出单、只预览）。
     *
     * @return array{date:string, dry_run:bool, results:list<array<string, mixed>>}
     */
    public function generateAll(?Carbon $date = null, ?int $subject = null, bool $force = false, bool $dryRun = false): array
    {
        $date ??= now();
        $subjects = DB::table('partner_settlement_items')->where('status', 'DUE')->distinct()->pluck('partner_subject_id')
            ->merge(DB::table('partner_debts')->where('stage', 'NETTING')->distinct()->pluck('partner_subject_id'))
            ->map(fn ($v) => (int) $v)->unique()->sort()->values();
        if ($subject !== null) {
            $subjects = $subjects->filter(fn ($s) => $s === $subject)->values();
        }
        $out = [];
        foreach ($subjects as $sid) {
            $cycle = $this->cycleFor($sid);
            if (! $force && ! self::isCycleDay($cycle, $date)) {
                continue;
            }
            $code = self::cycleCode($cycle, $date);
            foreach (['PURCHASE_PAYABLE', 'COMMISSION_INVOICE'] as $kind) {
                $r = $this->generateFor($sid, $kind, $code, $force, $dryRun);
                if ($r !== null) {
                    $out[] = $r;
                }
            }
        }

        return ['date' => $date->toDateString(), 'dry_run' => $dryRun, 'results' => $out];
    }

    /** @return array<string, mixed>|null */
    public function generateFor(int $subject, string $kind, string $cycleCode, bool $force = false, bool $dryRun = false): ?array
    {
        $mode = $kind === 'COMMISSION_INVOICE' ? 'MARKETPLACE' : 'RESALE';
        $q = fn () => DB::table('partner_settlement_items')->where('partner_subject_id', $subject)->where('status', 'DUE')->where('settle_mode', $mode);
        if ($dryRun) {
            $rows = $q()->get();
            if ($rows->isEmpty()) {
                return null;
            }
            $total = (int) $rows->sum('amount_cents');

            return ['partner_subject_id' => $subject, 'statement_kind' => $kind, 'cycle_code' => $cycleCode, 'items' => $rows->count(),
                'items_cents' => $total, 'would_carry' => ! $force && $total > 0 && $total < (int) config('billing.settlement.min_payout_cents')];
        }
        try {
            return DB::transaction(function () use ($subject, $kind, $cycleCode, $force, $q, $mode) {
                // 以伙伴档案行做这个伙伴的出单锁，并发出单 / 冲回串行
                $this->items->touchPartner($subject, null, null);
                $sp = DB::table('settlement_partners')->where('partner_subject_id', $subject)->lockForUpdate()->first();
                if ($mode === 'RESALE') {
                    $this->debts->tickCycle($subject, $cycleCode);
                }
                $exists = DB::table('partner_statements')->where('partner_subject_id', $subject)->where('cycle_code', $cycleCode)->where('statement_kind', $kind)->first();
                if ($exists !== null) {
                    return null;
                }
                $rows = $q()->lockForUpdate()->get();
                if ($rows->isEmpty()) {
                    return null;
                }
                $total = (int) $rows->sum('amount_cents');
                $min = (int) config('billing.settlement.min_payout_cents');
                if (! $force && $total > 0 && $total < $min) {
                    DB::table('settlement_partners')->where('id', $sp->id)->update(['carried_cents' => $total, 'updated_at' => now()]);

                    return ['partner_subject_id' => $subject, 'statement_kind' => $kind, 'cycle_code' => $cycleCode, 'carried_cents' => $total, 'statement_no' => null];
                }
                $company = $sp->partner_company_id !== null ? (int) $sp->partner_company_id : ($rows->whereNotNull('partner_company_id')->first()?->partner_company_id);
                $no = Ids::make('ST');
                DB::table('partner_statements')->insert([
                    'statement_no' => $no, 'partner_subject_id' => $subject, 'partner_company_id' => $company,
                    'cycle_code' => $cycleCode, 'statement_kind' => $kind, 'direction' => $total > 0 ? 'PAYABLE' : 'RECEIVABLE',
                    'status' => 'GENERATED', 'items_cents' => $total, 'commission_cents' => (int) $rows->sum('commission_cents'),
                    'min_payout_carried_cents' => (int) $sp->carried_cents,
                    'confirm_due_at' => self::addWorkdays(now(), (int) config('billing.settlement.confirm_workdays')),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $sid = (int) DB::table('partner_statements')->where('statement_no', $no)->value('id');
                DB::table('partner_settlement_items')->whereIn('id', $rows->pluck('id')->all())->update(['status' => 'IN_STATEMENT', 'statement_id' => $sid, 'updated_at' => now()]);
                DB::table('settlement_partners')->where('id', $sp->id)->update(['carried_cents' => 0, 'updated_at' => now()]);
                $offset = 0;
                if ($total > 0 && $mode === 'RESALE') {
                    $offset = $this->debts->net($subject, $total, $sid);
                }
                if ($total <= 0) {
                    if ($total < 0) {
                        $this->debts->open($subject, $company !== null ? (int) $company : null, -$total, 'REFUND', $sid, '本期退款冲回多于货款');
                    }
                    $this->finishNetted($sid, 0);
                } elseif ($total - $offset === 0) {
                    $this->finishNetted($sid, $offset);
                } else {
                    DB::table('partner_statements')->where('id', $sid)->update(['debt_offset_cents' => $offset, 'payable_cents' => $total - $offset, 'updated_at' => now()]);
                }
                $st = DB::table('partner_statements')->where('id', $sid)->first();

                return ['partner_subject_id' => $subject, 'statement_kind' => $kind, 'cycle_code' => $cycleCode, 'statement_no' => $st->statement_no,
                    'status' => $st->status, 'items_cents' => (int) $st->items_cents, 'debt_offset_cents' => (int) $st->debt_offset_cents, 'payable_cents' => (int) $st->payable_cents];
            });
        } catch (QueryException $e) {
            // 并发出单撞了唯一键：另一个进程已经出了
            if (DB::table('partner_statements')->where('partner_subject_id', $subject)->where('cycle_code', $cycleCode)->where('statement_kind', $kind)->exists()) {
                return null;
            }
            throw $e;
        }
    }

    /** 不用付现金的单：明细直接结清 */
    private function finishNetted(int $sid, int $offset): void
    {
        DB::table('partner_statements')->where('id', $sid)->update([
            'status' => 'NETTED', 'debt_offset_cents' => $offset, 'payable_cents' => 0, 'closed_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('partner_settlement_items')->where('statement_id', $sid)->where('status', 'IN_STATEMENT')->update(['status' => 'SETTLED', 'settled_at' => now(), 'updated_at' => now()]);
    }

    /**
     * 本单明细变了（异议剔出、冲回补负数行）后重算。应付不够抵（冲回比剩下的货款多）时，差额记欠款、应付置 0。
     * 调用方在事务里。
     */
    public function recalc(int $sid): void
    {
        $st = DB::table('partner_statements')->where('id', $sid)->lockForUpdate()->first();
        $items = (int) DB::table('partner_settlement_items')->where('statement_id', $sid)->where('status', 'IN_STATEMENT')->sum('amount_cents');
        $commission = (int) DB::table('partner_settlement_items')->where('statement_id', $sid)->where('status', 'IN_STATEMENT')->sum('commission_cents');
        $payable = $items - (int) $st->debt_offset_cents;
        if ($payable < 0) {
            $this->debts->open((int) $st->partner_subject_id, $st->partner_company_id !== null ? (int) $st->partner_company_id : null, -$payable, 'REFUND', $sid, '已出单后退款冲回');
            $payable = 0;
        }
        DB::table('partner_statements')->where('id', $sid)->update([
            'items_cents' => $items, 'commission_cents' => $commission, 'payable_cents' => $payable, 'updated_at' => now(),
        ]);
    }

    /** 每天：确认期过了的单自动确认（视为无异议，进待开票；不自动付款） */
    public function autoConfirm(): int
    {
        return DB::table('partner_statements')->whereIn('status', ['GENERATED', 'PARTIAL_DISPUTED'])->where('confirm_due_at', '<=', now())
            ->update(['status' => 'AWAITING_INVOICE', 'confirmed_at' => now(), 'auto_confirmed' => true, 'updated_at' => now()]);
    }

    // ---------------- 伙伴端 ----------------

    private function own(int $id, int $subject): object
    {
        $st = DB::table('partner_statements')->where('id', $id)->where('partner_subject_id', $subject)->first();

        return $st ?? throw BillingException::notFound('结算单不存在');
    }

    /** @param list<string> $allowed */
    private static function assertState(object $st, array $allowed): void
    {
        if (! in_array($st->status, $allowed, true)) {
            throw BillingException::conflict('STATE_CONFLICT', '结算单当前状态不能做这个操作', ['state' => $st->status, 'allowed' => $allowed]);
        }
    }

    public function confirm(int $id, int $subject, int $userId): object
    {
        return DB::transaction(function () use ($id, $subject, $userId) {
            $st = $this->own($id, $subject);
            $st = DB::table('partner_statements')->where('id', $st->id)->lockForUpdate()->first();
            self::assertState($st, ['GENERATED', 'PARTIAL_DISPUTED']);
            DB::table('partner_statements')->where('id', $st->id)->update(['status' => 'AWAITING_INVOICE', 'confirmed_at' => now(), 'confirmed_by' => $userId, 'updated_at' => now()]);

            return DB::table('partner_statements')->where('id', $st->id)->first();
        });
    }

    /** 按行异议：异议行剔出本单（DISPUTED，等平台裁定），本单重算，不卡整单 */
    public function dispute(int $id, int $subject, array $itemIds, string $reason, int $userId): object
    {
        return DB::transaction(function () use ($id, $subject, $itemIds, $reason) {
            $st = $this->own($id, $subject);
            $st = DB::table('partner_statements')->where('id', $st->id)->lockForUpdate()->first();
            self::assertState($st, ['GENERATED', 'PARTIAL_DISPUTED']);
            $rows = DB::table('partner_settlement_items')->where('statement_id', $st->id)->where('status', 'IN_STATEMENT')->whereIn('id', array_map('intval', $itemIds))->lockForUpdate()->get();
            if ($rows->isEmpty() || $rows->count() !== count(array_unique($itemIds))) {
                throw BillingException::invalid('INVALID_ITEMS', '异议的明细不在这张结算单里');
            }
            DB::table('partner_settlement_items')->whereIn('id', $rows->pluck('id')->all())->update([
                'status' => 'DISPUTED', 'statement_id' => null, 'dispute_reason' => mb_substr($reason, 0, 255), 'updated_at' => now(),
            ]);
            $this->recalc((int) $st->id);
            DB::table('partner_statements')->where('id', $st->id)->update(['status' => 'PARTIAL_DISPUTED', 'updated_at' => now()]);

            return DB::table('partner_statements')->where('id', $st->id)->first();
        });
    }

    /** 上传采购发票（伙伴 → 平台，金额 = 本单应付，抵销部分也照全额开，P6 A.4.3） */
    public function submitInvoice(int $id, int $subject, array $in, int $userId): object
    {
        return DB::transaction(function () use ($id, $subject, $in, $userId) {
            $st = $this->own($id, $subject);
            $st = DB::table('partner_statements')->where('id', $st->id)->lockForUpdate()->first();
            self::assertState($st, ['AWAITING_INVOICE']);
            if (trim((string) ($in['url'] ?? '')) !== '' && ! \App\Billing\Support\Limits::publicUrl(trim((string) $in['url']))) {
                throw BillingException::invalid('URL_NOT_ALLOWED', '发票链接只能是 http 或 https 的公网地址');
            }
            if ((int) $in['amount_cents'] !== (int) $st->payable_cents) {
                throw BillingException::invalid('INVOICE_AMOUNT_MISMATCH', '发票金额要等于本单需开票金额', ['payable_cents' => (int) $st->payable_cents]);
            }
            DB::table('partner_statements')->where('id', $st->id)->update([
                'status' => 'INVOICE_SUBMITTED', 'invoice_submitted_at' => now(), 'invoice_reject_note' => null,
                'invoice' => json_encode([
                    'invoice_no' => mb_substr((string) $in['invoice_no'], 0, 64), 'amount_cents' => (int) $in['amount_cents'],
                    'tax_code' => $in['tax_code'] ?? null, 'tax_rate_bp' => isset($in['tax_rate_bp']) ? (int) $in['tax_rate_bp'] : null,
                    'file_id' => $in['file_id'] ?? null, 'url' => trim((string) ($in['url'] ?? '')) ?: null, 'submitted_by' => $userId,
                ], JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            return DB::table('partner_statements')->where('id', $st->id)->first();
        });
    }

    /**
     * 结算款抵销（MH7，P6 A.4.3）：伙伴在已验票的单上主动把 X 元转预存款 / 补保证金。逐单、先验票、不可转回现金
     * （钱包类型自己的规则决定能不能提现，预存款默认不可提）。记账：借 应付伙伴货款 贷 伙伴的类型化钱包可用。
     * 抵满应付即 PAID（不用再付现金）。幂等键重放返回同一结果。
     */
    public function offset(int $id, int $subject, int $amount, string $walletCode, string $idem, int $userId): object
    {
        $walletCode = strtoupper($walletCode);
        if (! in_array($walletCode, (array) config('billing.settlement.offset_wallet_codes'), true)) {
            throw BillingException::invalid('WALLET_NOT_ALLOWED', '结算款只能抵销转入 '.implode(' / ', (array) config('billing.settlement.offset_wallet_codes')));
        }
        $this->typed->typeOrFail($walletCode, true);
        if ($amount <= 0) {
            throw BillingException::invalid('INVALID_AMOUNT', '抵销金额要大于 0');
        }

        return DB::transaction(function () use ($id, $subject, $amount, $walletCode, $idem, $userId) {
            $st = $this->own($id, $subject);
            $txKey = 'settle-offset:'.$st->id.':'.$idem;
            if (DB::table('wallet_txns')->where('idempotency_key', $txKey)->exists()) {
                return DB::table('partner_statements')->where('id', $st->id)->first();
            }
            $st = DB::table('partner_statements')->where('id', $st->id)->lockForUpdate()->first();
            self::assertState($st, ['INVOICE_VERIFIED']);
            if ($st->partner_company_id === null) {
                throw BillingException::conflict('PARTNER_COMPANY_UNKNOWN', '不知道这个伙伴的企业号，无法转入钱包');
            }
            $left = (int) $st->payable_cents - (int) $st->wallet_offset_cents - (int) $st->paid_cents;
            if ($amount > $left) {
                throw BillingException::conflict('OFFSET_EXCEEDS_PAYABLE', '抵销金额超过本单待付金额', ['payable_left_cents' => $left]);
            }
            $this->wallets->post((int) $st->partner_company_id, 'SETTLE_OFFSET', $st->statement_no, $txKey, [
                [Accounts::PARTNER_PAYABLE, 'D', $amount],
                [Accounts::TYPED_AVAILABLE, 'C', $amount, $walletCode],
            ], '结算款抵销转入 '.$walletCode.' '.$st->statement_no, $userId);
            $off = (int) $st->wallet_offset_cents + $amount;
            $done = $off + (int) $st->paid_cents >= (int) $st->payable_cents;
            DB::table('partner_statements')->where('id', $st->id)->update(['wallet_offset_cents' => $off, 'updated_at' => now()]
                + ($done ? ['status' => 'PAID', 'paid_at' => now()] : []));
            if ($done) {
                $this->settleItems((int) $st->id);
            }

            return DB::table('partner_statements')->where('id', $st->id)->first();
        });
    }

    private function settleItems(int $sid): void
    {
        DB::table('partner_settlement_items')->where('statement_id', $sid)->where('status', 'IN_STATEMENT')->update(['status' => 'SETTLED', 'settled_at' => now(), 'updated_at' => now()]);
    }

    // ---------------- 平台端 ----------------

    public function review(int $id, int $operator): object
    {
        DB::table('partner_statements')->where('id', $id)->update(['reviewed_by' => $operator, 'reviewed_at' => now(), 'updated_at' => now()]);

        return DB::table('partner_statements')->where('id', $id)->first() ?? throw BillingException::notFound('结算单不存在');
    }

    public function verifyInvoice(int $id, bool $approve, int $operator, ?string $note): object
    {
        return DB::transaction(function () use ($id, $approve, $operator, $note) {
            $st = DB::table('partner_statements')->where('id', $id)->lockForUpdate()->first() ?? throw BillingException::notFound('结算单不存在');
            self::assertState($st, ['INVOICE_SUBMITTED']);
            DB::table('partner_statements')->where('id', $st->id)->update($approve
                ? ['status' => 'INVOICE_VERIFIED', 'invoice_verified_by' => $operator, 'invoice_verified_at' => now(), 'updated_at' => now()]
                : ['status' => 'AWAITING_INVOICE', 'invoice_reject_note' => $note !== null ? mb_substr($note, 0, 255) : '发票不符', 'updated_at' => now()]);

            return DB::table('partner_statements')->where('id', $st->id)->first();
        });
    }

    /** 财务发起付款（双人的第一步）：金额 = 应付 − 已抵销 */
    public function requestPay(int $id, int $operator, ?string $note): array
    {
        return DB::transaction(function () use ($id, $operator, $note) {
            $st = DB::table('partner_statements')->where('id', $id)->lockForUpdate()->first() ?? throw BillingException::notFound('结算单不存在');
            self::assertState($st, ['INVOICE_VERIFIED']);
            $amount = (int) $st->payable_cents - (int) $st->wallet_offset_cents - (int) $st->paid_cents;
            $op = $this->createOp('PAY', 'statement', (int) $st->id, $amount, [], $operator, $note);
            DB::table('partner_statements')->where('id', $st->id)->update(['status' => 'PAY_PENDING_APPROVAL', 'pay_op_no' => $op['op_no'], 'updated_at' => now()]);

            return $op;
        });
    }

    /** 平台确认收到伙伴对公付款（应付平台款，双人第一步） */
    public function requestReceivableReceived(int $id, int $amount, string $serial, int $operator, ?string $note): array
    {
        $st = DB::table('partner_statements')->where('id', $id)->first() ?? throw BillingException::notFound('结算单不存在');
        self::assertState($st, ['RECEIVABLE_ISSUED', 'OVERDUE']);
        $left = (int) $st->payable_cents - (int) $st->paid_cents;
        if ($amount <= 0 || $amount > $left) {
            throw BillingException::invalid('INVALID_AMOUNT', '收款金额要在 0 到待收金额之间', ['left_cents' => $left]);
        }

        return $this->createOp('RECEIVABLE_RECEIVED', 'statement', (int) $st->id, $amount, ['bank_serial_no' => mb_substr($serial, 0, 64)], $operator, $note);
    }

    /** 手工调账 / 异议裁定（VOID、ADJUST），双人第一步。amount 可正可负（正 = 补给伙伴，负 = 扣回） */
    public function requestAdjust(int $subject, ?int $itemId, string $outcome, int $amount, string $reason, int $operator): array
    {
        $outcome = strtoupper($outcome);
        if (! in_array($outcome, ['ADJUST', 'VOID'], true)) {
            throw BillingException::invalid('INVALID_OUTCOME', 'outcome 只能是 ADJUST / VOID');
        }
        if ($itemId !== null) {
            $it = DB::table('partner_settlement_items')->where('id', $itemId)->first() ?? throw BillingException::notFound('明细不存在');
            if ($it->status !== 'DISPUTED') {
                throw BillingException::conflict('STATE_CONFLICT', '只有异议中的明细能裁定', ['state' => $it->status, 'allowed' => ['DISPUTED']]);
            }
            $subject = (int) $it->partner_subject_id;
        } elseif ($amount === 0) {
            throw BillingException::invalid('INVALID_AMOUNT', '调账金额不能为 0');
        }

        return $this->createOp('ADJUST', $itemId !== null ? 'item' : 'partner', $itemId ?? $subject, $amount,
            ['outcome' => $outcome, 'partner_subject_id' => $subject, 'reason' => mb_substr($reason, 0, 255)], $operator, $reason);
    }

    /** 异议裁定：维持原明细（回到 DUE，进下一期），单人即可（不改金额） */
    public function keepDisputed(int $itemId): object
    {
        $n = DB::table('partner_settlement_items')->where('id', $itemId)->where('status', 'DISPUTED')->update(['status' => 'DUE', 'updated_at' => now()]);
        if ($n === 0) {
            throw BillingException::conflict('STATE_CONFLICT', '只有异议中的明细能裁定', ['allowed' => ['DISPUTED']]);
        }

        return DB::table('partner_settlement_items')->where('id', $itemId)->first();
    }

    public function close(int $id): object
    {
        $n = DB::table('partner_statements')->where('id', $id)->where('status', 'PAID')->update(['status' => 'CLOSED', 'closed_at' => now(), 'updated_at' => now()]);
        $st = DB::table('partner_statements')->where('id', $id)->first() ?? throw BillingException::notFound('结算单不存在');
        if ($n === 0 && $st->status !== 'CLOSED') {
            throw BillingException::conflict('STATE_CONFLICT', '只有已付款的结算单能关闭', ['state' => $st->status, 'allowed' => ['PAID']]);
        }

        return $st;
    }

    // ---------------- 双人操作 ----------------

    /** @return array<string, mixed> */
    public function createOp(string $kind, string $targetType, int $targetId, int $amount, array $payload, int $operator, ?string $note): array
    {
        if ($operator <= 0) {
            throw BillingException::conflict('DUAL_REVIEW_REQUIRED', '发起人不能为空');
        }
        TwoPerson::assertRequester($operator);
        if (DB::table('settlement_ops')->where('kind', $kind)->where('target_type', $targetType)->where('target_id', $targetId)->where('status', 'PENDING')->exists()) {
            throw BillingException::conflict('DUPLICATE', '已有一笔同类操作在等审批');
        }
        $no = Ids::make('SO');
        DB::table('settlement_ops')->insert([
            'op_no' => $no, 'kind' => $kind, 'target_type' => $targetType, 'target_id' => $targetId, 'amount_cents' => $amount,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'status' => 'PENDING', 'requested_by' => $operator,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return self::presentOp(DB::table('settlement_ops')->where('op_no', $no)->first());
    }

    /** 审批通过并执行（审批人 ≠ 发起人）。重复审批返回原结果。 */
    public function approveOp(string $opNo, int $reviewer, array $in): array
    {
        $op = DB::transaction(function () use ($opNo, $reviewer, $in) {
            $op = DB::table('settlement_ops')->where('op_no', $opNo)->lockForUpdate()->first() ?? throw BillingException::notFound('操作单不存在');
            if ($op->status === 'APPROVED') {
                return $op;
            }
            if ($op->status !== 'PENDING') {
                throw BillingException::conflict('STATE_CONFLICT', '操作单已处理', ['state' => $op->status, 'allowed' => ['PENDING']]);
            }
            TwoPerson::assertPair((int) $op->requested_by, $reviewer, BillingException::conflict('DUAL_REVIEW_REQUIRED', '发起人和审批人必须是不同的人'));
            $txn = null;
            switch ($op->kind) {
                case 'PAY':
                    $serial = trim((string) ($in['bank_serial_no'] ?? ''));
                    if ($serial === '') {
                        throw BillingException::invalid('BANK_SERIAL_REQUIRED', '付款审批要录银行流水号');
                    }
                    $st = DB::table('partner_statements')->where('id', $op->target_id)->lockForUpdate()->first();
                    self::assertState($st, ['PAY_PENDING_APPROVAL']);
                    DB::table('partner_statements')->where('id', $st->id)->update([
                        'status' => 'PAID', 'paid_cents' => (int) $st->paid_cents + (int) $op->amount_cents, 'bank_serial_no' => mb_substr($serial, 0, 64),
                        'paid_at' => now(), 'updated_at' => now(),
                    ]);
                    $this->settleItems((int) $st->id);
                    break;
                case 'DEPOSIT_DEDUCT':
                    $txn = $this->debts->executeDeposit($op, $reviewer);
                    break;
                case 'RECEIVABLE_RECEIVED':
                    $this->debts->executeReceivable($op, $reviewer);
                    break;
                case 'ADJUST':
                    $this->executeAdjust($op);
                    break;
                case 'DEBT_TO_PENALTY':
                    $this->debts->executePenalty($op, $reviewer);
                    break;
            }
            DB::table('settlement_ops')->where('id', $op->id)->update([
                'status' => 'APPROVED', 'reviewed_by' => $reviewer, 'reviewed_at' => now(), 'txn_no' => $txn,
                'review_note' => isset($in['note']) ? mb_substr((string) $in['note'], 0, 255) : null, 'updated_at' => now(),
            ]);

            return DB::table('settlement_ops')->where('id', $op->id)->first();
        });
        $this->outbox->dispatch(20);

        return self::presentOp($op);
    }

    private function executeAdjust(object $op): void
    {
        $p = json_decode((string) $op->payload, true) ?: [];
        $subject = (int) ($p['partner_subject_id'] ?? 0);
        $company = DB::table('settlement_partners')->where('partner_subject_id', $subject)->value('partner_company_id');
        if ($op->target_type === 'item') {
            $it = DB::table('partner_settlement_items')->where('id', $op->target_id)->lockForUpdate()->first();
            if ($it === null || $it->status !== 'DISPUTED') {
                throw BillingException::conflict('STATE_CONFLICT', '明细已不在异议中', ['state' => $it?->status, 'allowed' => ['DISPUTED']]);
            }
            DB::table('partner_settlement_items')->where('id', $it->id)->update(['status' => 'VOID', 'updated_at' => now()]);
        }
        if (($p['outcome'] ?? 'ADJUST') === 'ADJUST' && (int) $op->amount_cents !== 0) {
            $amt = (int) $op->amount_cents;
            DB::table('partner_settlement_items')->insert([
                'item_no' => Ids::make('SI'), 'idempotency_key' => 'adjust:'.$op->op_no, 'partner_subject_id' => $subject, 'partner_company_id' => $company,
                'item_type' => 'ADJUST', 'basis_cents' => $amt, 'commission_cents' => 0, 'amount_cents' => $amt, 'status' => 'DUE', 'settle_due_at' => now(),
                'parent_item_id' => $op->target_type === 'item' ? $op->target_id : null, 'settle_mode' => 'RESALE',
                'note' => mb_substr('调账 '.$op->op_no.' '.($p['reason'] ?? ''), 0, 255), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function rejectOp(string $opNo, int $reviewer, ?string $note): array
    {
        $op = DB::transaction(function () use ($opNo, $reviewer, $note) {
            $op = DB::table('settlement_ops')->where('op_no', $opNo)->lockForUpdate()->first() ?? throw BillingException::notFound('操作单不存在');
            if ($op->status !== 'PENDING') {
                throw BillingException::conflict('STATE_CONFLICT', '操作单已处理', ['state' => $op->status, 'allowed' => ['PENDING']]);
            }
            if ($op->kind === 'PAY') {
                DB::table('partner_statements')->where('id', $op->target_id)->where('status', 'PAY_PENDING_APPROVAL')->update(['status' => 'INVOICE_VERIFIED', 'pay_op_no' => null, 'updated_at' => now()]);
            }
            DB::table('settlement_ops')->where('id', $op->id)->update([
                'status' => 'REJECTED', 'reviewed_by' => $reviewer, 'reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 255) : null, 'updated_at' => now(),
            ]);

            return DB::table('settlement_ops')->where('id', $op->id)->first();
        });

        return self::presentOp($op);
    }

    // ---------------- 展示 ----------------

    /** @return array<string, mixed> */
    public static function presentOp(object $op): array
    {
        return [
            'id' => (int) $op->id, 'op_no' => $op->op_no, 'kind' => $op->kind, 'target_type' => $op->target_type, 'target_id' => (int) $op->target_id,
            'amount_cents' => (int) $op->amount_cents, 'payload' => json_decode((string) $op->payload, true), 'status' => $op->status,
            'initiator_id' => (int) $op->requested_by, 'approver_id' => (int) $op->reviewed_by ?: null,
            'requested_by' => (int) $op->requested_by, 'reviewed_by' => (int) $op->reviewed_by ?: null,
            'note' => $op->note, 'review_note' => $op->review_note, 'txn_no' => $op->txn_no,
            'created_at' => Carbon::parse($op->created_at)->toIso8601String(),
            'reviewed_at' => $op->reviewed_at ? Carbon::parse($op->reviewed_at)->toIso8601String() : null,
        ];
    }

    /** @return array<string, mixed> */
    public function present(object $st, bool $withItems = false): array
    {
        $out = [
            'id' => (int) $st->id, 'statement_no' => $st->statement_no, 'partner_subject_id' => (int) $st->partner_subject_id,
            'partner_company_id' => $st->partner_company_id !== null ? (int) $st->partner_company_id : null,
            'cycle_code' => $st->cycle_code, 'statement_kind' => $st->statement_kind, 'direction' => $st->direction, 'status' => $st->status,
            'items_cents' => (int) $st->items_cents, 'commission_cents' => (int) $st->commission_cents, 'debt_offset_cents' => (int) $st->debt_offset_cents,
            'payable_cents' => (int) $st->payable_cents, 'wallet_offset_cents' => (int) $st->wallet_offset_cents, 'paid_cents' => (int) $st->paid_cents,
            'left_cents' => max(0, (int) $st->payable_cents - (int) $st->wallet_offset_cents - (int) $st->paid_cents),
            // 需开票金额（伙伴 → 平台的采购发票，抵销部分也照开）
            'invoice_required_cents' => $st->direction === 'PAYABLE' ? (int) $st->payable_cents : 0,
            'min_payout_carried_cents' => (int) $st->min_payout_carried_cents,
            'confirm_due_at' => $st->confirm_due_at ? Carbon::parse($st->confirm_due_at)->toIso8601String() : null,
            'confirmed_at' => $st->confirmed_at ? Carbon::parse($st->confirmed_at)->toIso8601String() : null,
            'auto_confirmed' => (bool) $st->auto_confirmed,
            'invoice' => json_decode((string) $st->invoice, true), 'invoice_reject_note' => $st->invoice_reject_note,
            'invoice_verified_at' => $st->invoice_verified_at ? Carbon::parse($st->invoice_verified_at)->toIso8601String() : null,
            'pay_op_no' => $st->pay_op_no, 'bank_serial_no' => $st->bank_serial_no,
            'paid_at' => $st->paid_at ? Carbon::parse($st->paid_at)->toIso8601String() : null,
            'due_at' => $st->due_at ? Carbon::parse($st->due_at)->toIso8601String() : null,
            'debt_id' => $st->debt_id !== null ? (int) $st->debt_id : null,
            'created_at' => Carbon::parse($st->created_at)->toIso8601String(),
        ];
        if ($withItems) {
            $out['items'] = DB::table('partner_settlement_items')->where('statement_id', $st->id)->orderBy('id')->get()
                ->map(fn ($it) => $this->items->presentItem($it))->all();
        }

        return $out;
    }
}
