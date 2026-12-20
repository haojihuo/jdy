<?php

namespace App\Billing\Commission;

use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\Support\TwoPerson;
use App\Billing\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 推广佣金月度账单（契约 product/20 V2）。
 *
 *   出账：每月 1 号（billing:commission statements；run 也会补出）给上月出账单，每个伙伴主体一张（同一账期只有一张有效账单，幂等）。
 *         进单的明细 = 还没进过账单、冷静期截止 ≤ 截止线（账期次月 1 日 0 点，北京时间）的 PENDING / DUE 明细 + 全部 DUE 追偿明细。
 *   双审：GENERATED →（平台审核人 A 初审）FIRST_APPROVED →（另一位平台审核人 B 复核，B ≠ A）CREDITED：
 *         先用净额抵历史欠款，剩下的「借 PLATFORM_COMMISSION 贷 伙伴企业 推广收益钱包」入账；净额为负（追偿多于计提）就记欠款，下期先抵。
 *   驳回：任一步可驳回，账单作废（live_key 置空），明细退回 DUE，下次出账再进。
 * 提现：钱进钱包后走现有提现流程（见 CommissionWallet）。
 */
class CommissionStatementService
{
    public function __construct(private readonly WalletService $wallets) {}

    private static function tz(): string
    {
        return (string) config('billing.commission.timezone', 'Asia/Shanghai');
    }

    /** 账期 YYYY-MM 的截止线（次月 1 日 0 点，账期时区）→ 应用时区 */
    public static function cutoff(string $period): Carbon
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw BillingException::invalid('INVALID_PERIOD', '账期格式是 YYYY-MM');
        }

        return Carbon::createFromFormat('Y-m-d H:i:s', $period.'-01 00:00:00', self::tz())->addMonthNoOverflow()->setTimezone(config('app.timezone'));
    }

    /** 上一个账期（相对 $now，账期时区） */
    public static function lastPeriod(?Carbon $now = null): string
    {
        return ($now ?? now())->copy()->setTimezone(self::tz())->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    }

    /**
     * 出账（幂等：同一伙伴同一账期已有有效账单就跳过）。
     *
     * @return array{period:string, generated:int, skipped:int, statements:list<array<string,mixed>>}
     */
    public function generate(string $period, ?int $subject = null, bool $dryRun = false): array
    {
        $cutoff = self::cutoff($period);
        if ($cutoff->gt(now())) {
            throw BillingException::conflict('PERIOD_NOT_CLOSED', '账期还没结束，不能出账', ['period' => $period]);
        }
        $eligible = fn () => DB::table('commission_items')->whereNull('statement_id')
            ->where(fn ($q) => $q->where(fn ($a) => $a->whereIn('status', ['PENDING', 'DUE'])->where('cooling_ends_at', '<=', $cutoff))
                ->orWhere(fn ($c) => $c->where('item_type', 'CLAWBACK')->where('status', 'DUE')));
        $subjects = $eligible()->when($subject !== null, fn ($q) => $q->where('subject_id', $subject))->distinct()->orderBy('subject_id')->pluck('subject_id')->map(fn ($v) => (int) $v)->all();
        $out = ['period' => $period, 'generated' => 0, 'skipped' => 0, 'statements' => []];
        foreach ($subjects as $sid) {
            if (DB::table('commission_statements')->where('subject_id', $sid)->where('period', $period)->where('live_key', 1)->exists()) {
                $out['skipped']++;

                continue;
            }
            if ($dryRun) {
                $items = $eligible()->where('subject_id', $sid)->get();
                $out['statements'][] = ['subject_id' => $sid, 'item_count' => $items->count(), 'net_cents' => (int) $items->sum('amount_cents'), 'dry_run' => true];

                continue;
            }
            $st = DB::transaction(function () use ($sid, $period, $cutoff, $eligible) {
                if (DB::table('commission_statements')->where('subject_id', $sid)->where('period', $period)->where('live_key', 1)->lockForUpdate()->exists()) {
                    return null;
                }
                $items = $eligible()->where('subject_id', $sid)->lockForUpdate()->get();
                if ($items->isEmpty()) {
                    return null;
                }
                $accrual = (int) $items->where('amount_cents', '>', 0)->sum('amount_cents');
                $claw = -(int) $items->where('amount_cents', '<', 0)->sum('amount_cents');
                $net = $accrual - $claw;
                $debt = (int) DB::table('commission_debts')->where('subject_id', $sid)->where('status', 'OPEN')->sum('remaining_cents');
                $offset = min(max(0, $net), $debt);
                $company = $items->whereNotNull('partner_company_id')->sortByDesc('id')->first()?->partner_company_id;
                $no = Ids::make('CS');
                $id = DB::table('commission_statements')->insertGetId([
                    'statement_no' => $no, 'subject_id' => $sid, 'partner_company_id' => $company, 'period' => $period, 'live_key' => 1,
                    'cutoff_at' => $cutoff, 'item_count' => $items->count(), 'accrual_cents' => $accrual, 'clawback_cents' => $claw, 'net_cents' => $net,
                    'debt_offset_cents' => $offset, 'payable_cents' => max(0, $net - $offset), 'new_debt_cents' => max(0, -$net),
                    'status' => 'GENERATED', 'wallet_code' => CommissionWallet::code(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('commission_items')->whereIn('id', $items->pluck('id')->all())->update(['statement_id' => $id, 'status' => 'IN_STATEMENT', 'updated_at' => now()]);

                return DB::table('commission_statements')->where('id', $id)->first();
            });
            if ($st === null) {
                $out['skipped']++;

                continue;
            }
            $out['generated']++;
            $out['statements'][] = $this->present($st);
        }

        return $out;
    }

    private function find(int $id): object
    {
        return DB::table('commission_statements')->where('id', $id)->first() ?? throw BillingException::notFound('账单不存在');
    }

    /**
     * 双审：第一个人通过 = 初审；另一个人再通过 = 复核并入钱包。同一个人不能两步都做。
     *
     * @return array<string, mixed>
     */
    public function approve(int $id, int $reviewer, ?string $note = null): array
    {
        if ($reviewer <= 0) {
            throw BillingException::conflict('DUAL_REVIEW_REQUIRED', '审核人不能为空');
        }
        $st = DB::transaction(function () use ($id, $reviewer, $note) {
            $st = DB::table('commission_statements')->where('id', $id)->lockForUpdate()->first() ?? throw BillingException::notFound('账单不存在');
            if ($st->status === 'GENERATED') {
                TwoPerson::assertReviewer($reviewer);
                DB::table('commission_statements')->where('id', $id)->update([
                    'status' => 'FIRST_APPROVED', 'first_reviewer_id' => $reviewer, 'first_reviewed_at' => now(),
                    'review_note' => $note !== null ? mb_substr($note, 0, 255) : null, 'updated_at' => now(),
                ]);

                return DB::table('commission_statements')->where('id', $id)->first();
            }
            if ($st->status !== 'FIRST_APPROVED') {
                throw BillingException::conflict('STATE_CONFLICT', '账单已处理', ['state' => $st->status, 'allowed' => ['GENERATED', 'FIRST_APPROVED']]);
            }
            TwoPerson::assertPair((int) $st->first_reviewer_id, $reviewer, BillingException::conflict('DUAL_REVIEW_REQUIRED', '初审和复核必须是两个不同的人'));

            return $this->credit($st, $reviewer, $note);
        });

        return $this->present($st);
    }

    /** 复核通过：抵欠款 → 入钱包 / 记欠款 → 明细 SETTLED（事务里、账单已锁） */
    private function credit(object $st, int $reviewer, ?string $note): object
    {
        $items = DB::table('commission_items')->where('statement_id', $st->id)->lockForUpdate()->get();
        // 账单里的明细可能在审核期间被退款冲过（追偿另起负数明细，不改本单），这里以明细当前金额为准
        $net = (int) $items->sum('amount_cents');
        $company = $st->partner_company_id !== null ? (int) $st->partner_company_id : null;
        $offset = 0;
        $newDebt = 0;
        if ($net > 0) {
            $left = $net;
            foreach (DB::table('commission_debts')->where('subject_id', $st->subject_id)->where('status', 'OPEN')->orderBy('id')->lockForUpdate()->get() as $d) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, (int) $d->remaining_cents);
                $remaining = (int) $d->remaining_cents - $take;
                DB::table('commission_debts')->where('id', $d->id)->update(['remaining_cents' => $remaining, 'status' => $remaining <= 0 ? 'CLEARED' : 'OPEN', 'updated_at' => now()]);
                DB::table('commission_debt_applications')->insert(['debt_id' => $d->id, 'statement_id' => $st->id, 'amount_cents' => $take, 'created_at' => now()]);
                $left -= $take;
                $offset += $take;
            }
        } elseif ($net < 0) {
            $newDebt = -$net;
            DB::table('commission_debts')->insert([
                'subject_id' => $st->subject_id, 'amount_cents' => $newDebt, 'remaining_cents' => $newDebt, 'origin_statement_id' => $st->id,
                'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $payable = max(0, $net - $offset);
        $txn = null;
        $code = (string) ($st->wallet_code ?: CommissionWallet::code());
        if ($payable > 0) {
            if ($company === null || $company <= 0) {
                throw BillingException::conflict('PARTNER_NO_COMPANY', '这个伙伴没有企业账号，推广收益无处入账（自然人伙伴请先绑定企业）', ['subject_id' => (int) $st->subject_id]);
            }
            $txn = $this->wallets->post($company, 'COMMISSION_CREDIT', $st->statement_no, 'commission-credit:'.$st->statement_no, [
                [Accounts::COMMISSION, 'D', $payable],
                [Accounts::TYPED_AVAILABLE, 'C', $payable, $code],
            ], '推广佣金 '.$st->period.' 账单 '.$st->statement_no, $reviewer)['txn_no'];
        }
        DB::table('commission_items')->where('statement_id', $st->id)->update(['status' => 'SETTLED', 'updated_at' => now()]);
        DB::table('commission_statements')->where('id', $st->id)->update([
            'status' => 'CREDITED', 'second_reviewer_id' => $reviewer, 'second_reviewed_at' => now(),
            'net_cents' => $net, 'debt_offset_cents' => $offset, 'payable_cents' => $payable, 'new_debt_cents' => $newDebt,
            'txn_no' => $txn, 'credited_at' => now(), 'wallet_code' => $code,
            'review_note' => $note !== null ? mb_substr($note, 0, 255) : $st->review_note, 'updated_at' => now(),
        ]);

        return DB::table('commission_statements')->where('id', $st->id)->first();
    }

    /** @return array<string, mixed> */
    public function reject(int $id, int $reviewer, string $reason): array
    {
        if (trim($reason) === '') {
            throw BillingException::invalid('REASON_REQUIRED', '驳回要写原因');
        }
        $st = DB::transaction(function () use ($id, $reviewer, $reason) {
            $st = DB::table('commission_statements')->where('id', $id)->lockForUpdate()->first() ?? throw BillingException::notFound('账单不存在');
            if (! in_array($st->status, ['GENERATED', 'FIRST_APPROVED'], true)) {
                throw BillingException::conflict('STATE_CONFLICT', '账单已处理', ['state' => $st->status, 'allowed' => ['GENERATED', 'FIRST_APPROVED']]);
            }
            DB::table('commission_items')->where('statement_id', $id)->update(['statement_id' => null, 'status' => DB::raw("CASE WHEN amount_cents = 0 THEN 'VOID' ELSE 'DUE' END"), 'updated_at' => now()]);
            DB::table('commission_statements')->where('id', $id)->update([
                'status' => 'REJECTED', 'live_key' => null, 'reject_reason' => mb_substr($reason, 0, 255),
                $st->status === 'GENERATED' ? 'first_reviewer_id' : 'second_reviewer_id' => $reviewer,
                $st->status === 'GENERATED' ? 'first_reviewed_at' : 'second_reviewed_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('commission_statements')->where('id', $id)->first();
        });

        return $this->present($st);
    }

    /** @return array<string, mixed> */
    public function present(object $s, bool $withItems = false): array
    {
        $out = [
            'id' => (int) $s->id, 'statement_no' => $s->statement_no, 'subject_id' => (int) $s->subject_id,
            'partner_company_id' => $s->partner_company_id !== null ? (int) $s->partner_company_id : null,
            'period' => $s->period, 'cutoff_at' => Carbon::parse($s->cutoff_at)->toIso8601String(), 'item_count' => (int) $s->item_count,
            'accrual_cents' => (int) $s->accrual_cents, 'clawback_cents' => (int) $s->clawback_cents, 'net_cents' => (int) $s->net_cents,
            'debt_offset_cents' => (int) $s->debt_offset_cents, 'payable_cents' => (int) $s->payable_cents, 'new_debt_cents' => (int) $s->new_debt_cents,
            'status' => $s->status,
            'first_reviewer_id' => $s->first_reviewer_id !== null ? (int) $s->first_reviewer_id : null,
            'first_reviewed_at' => $s->first_reviewed_at ? Carbon::parse($s->first_reviewed_at)->toIso8601String() : null,
            'second_reviewer_id' => $s->second_reviewer_id !== null ? (int) $s->second_reviewer_id : null,
            'second_reviewed_at' => $s->second_reviewed_at ? Carbon::parse($s->second_reviewed_at)->toIso8601String() : null,
            'next_step' => match ($s->status) {
                'GENERATED' => 'first_review', 'FIRST_APPROVED' => 'second_review', default => null,
            },
            'review_note' => $s->review_note, 'reject_reason' => $s->reject_reason, 'wallet_code' => $s->wallet_code, 'txn_no' => $s->txn_no,
            'credited_at' => $s->credited_at ? Carbon::parse($s->credited_at)->toIso8601String() : null,
            'created_at' => $s->created_at ? Carbon::parse($s->created_at)->toIso8601String() : null,
        ];
        if ($withItems) {
            $out['items'] = DB::table('commission_items')->where('statement_id', $s->id)->orderBy('id')->get()->map(fn ($i) => CommissionService::presentItem($i))->all();
        }

        return $out;
    }
}
