<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 退出资金与权益结算编排（P1 §6.4，Z4 / D1 / D10）。每一步一行 pt_exit_settlements，按 seq 顺序执行，
 * 前一步没成功后面的不做；每步对 billing 的调用都带固定幂等键，失败下次定时重试。
 *
 * 进入 EXITING 时（startExit）：
 *   1 END_GRANTS       撤回该身份的租户资源加成（DELETE grants）
 *   2 CLAWBACK_GIFTS   收回礼包未用部分
 *   3 FREEZE_DEPOSIT   保证金里这个身份对应的部分（套餐要求额，不超过可用余额）转冻结
 * 义务清单全部结清、转 EXITED 时（onExited）：
 *   4 FEE_REFUND       年费：自愿退出默认不退（套餐配 PRORATA 才按天退）；平台原因按剩余天数退；退到现金余额（D10）。
 *                      按「所有未作废、结束日在退出开始之后」的已付计期段各自对原单退（X1，R2 P1-3：提前续费的下一期全额退，当前期按天退）
 *   5 PREPAID_TO_CASH  预存款余额转入企业现金余额（D1）——只有主体的所有身份都结束时才做（钱包按主体开立）。
 *                      X1（R2 P1-1）：排在年费退款之后（预存款付的年费退款会退回预存款）；之后晚到的退款由 sweepExitedPrepaid() 每天兜底再转
 *   6 DEPOSIT_REFUND   保证金冻结 90 天（平台原因为 0）后：先把应缴额推给 billing（X1，R2 P0-1）→ 有申诉中的违约账单则顺延 →
 *                      unfreeze → 用保证金补缴已执行未缴清的违约账单（R2 P1-4）→ 余下 refund-to-cash（Z4）
 * 自然人主体没有企业钱包和租户，资金步骤全部跳过。
 *
 * X1（R2 P1-5）：FREEZE_DEPOSIT / PREPAID_TO_CASH / DEPOSIT_REFUND 的金额第一次执行前就写进本行（amount_cents / result），
 * 重试一律用已存金额（billing 同键不同金额会 409，「billing 已成功、响应丢失」后不能重算）；只有 billing 明确业务拒绝（键没用掉）时才清掉重算。
 */
class ExitSettlement
{
    public const STEPS = ['END_GRANTS' => 1, 'CLAWBACK_GIFTS' => 2, 'FREEZE_DEPOSIT' => 3, 'FEE_REFUND' => 4, 'PREPAID_TO_CASH' => 5, 'DEPOSIT_REFUND' => 6];

    public function __construct(
        private readonly BillingClient $billing,
        private readonly PlanCatalog $plans,
        private readonly GiftService $gifts,
    ) {}

    public function planOnExiting(object $m): void
    {
        foreach (['END_GRANTS', 'CLAWBACK_GIFTS', 'FREEZE_DEPOSIT'] as $step) {
            $this->add($m, $step, 0, now());
        }
    }

    public function planOnExited(object $m): void
    {
        $plan = $this->plans->plan((int) $m->plan_id);
        $platform = in_array((string) $m->exit_reason_type, ['PLATFORM'], true);
        $otherLive = DB::table('pt_memberships')->where('subject_id', $m->subject_id)->where('id', '!=', $m->id)->whereNotNull('live_key')->exists();
        if (! $otherLive) {
            $this->add($m, 'PREPAID_TO_CASH', 0, now());
        }
        $segments = $this->feeRefundSegments($m, $plan, $platform);
        $refund = array_sum(array_column($segments, 'amount_cents'));
        if ($refund > 0) {
            $this->add($m, 'FEE_REFUND', $refund, now(), ['segments' => $segments]);
        }
        $holdDays = $platform ? 0 : (int) config('partner.lifecycle.deposit_hold_days', 90);
        $this->add($m, 'DEPOSIT_REFUND', 0, Clock::now()->addDays($holdDays));
    }

    /** 年费退款额合计（兼容旧调用） */
    public function feeRefundCents(object $m, object $plan, bool $platform): int
    {
        return array_sum(array_column($this->feeRefundSegments($m, $plan, $platform), 'amount_cents'));
    }

    /**
     * 年费退款明细（X1，R2 P1-3）：所有未作废、已开始计期（starts_at 非空）、结束日在退出开始之后的已付段（NEW / RENEW / UPGRADE），
     * 每段按「退出开始 → 段末」占全段的比例退该段实付；还没开始的段（提前续费的下一期）全额退。FREE- 段没有钱，跳过。
     *
     * @return list<array{order_no:string, amount_cents:int}>
     */
    public function feeRefundSegments(object $m, object $plan, bool $platform): array
    {
        if (! $platform && (string) $plan->exit_fee_refund !== 'PRORATA') {
            return [];
        }
        $from = Clock::now()->parse((string) ($m->exit_started_at ?? now()));
        $out = [];
        $rows = DB::table('pt_membership_periods')->where('membership_id', $m->id)->whereNull('voided_at')->whereNotNull('starts_at')->whereNotNull('ends_at')
            ->where('paid_cents', '>', 0)->orderBy('starts_at')->get();
        foreach ($rows as $period) {
            if (str_starts_with((string) $period->order_no, 'FREE-')) {
                continue;
            }
            $start = Clock::now()->parse((string) $period->starts_at);
            $end = Clock::now()->parse((string) $period->ends_at);
            if (! $end->greaterThan($from)) {
                continue;
            }
            $total = max(1, (int) $start->diffInDays($end));
            $left = $start->greaterThanOrEqualTo($from) ? $total : max(0, (int) $from->diffInDays($end, false));
            $amount = (int) floor((int) $period->paid_cents * min($left, $total) / $total);
            if ($amount > 0) {
                $out[] = ['order_no' => (string) $period->order_no, 'amount_cents' => $amount];
            }
        }

        return $out;
    }

    /**
     * X1（R2 P1-1 兜底）：主体全部身份已退出、早先已做过 PREPAID_TO_CASH 的企业，预存款又有了余额（晚到的续费款 / 升级款退款退回了预存款）
     * → 再转一次企业现金余额。每天由 partner:lifecycle 调；只看最近 400 天内退出的。
     */
    public function sweepExitedPrepaid(int $limit = 100): int
    {
        $wallet = (string) config('partner.lifecycle.prepaid_wallet');
        $n = 0;
        $companies = DB::table('pt_exit_settlements as s')->join('pt_memberships as m', 'm.id', '=', 's.membership_id')
            ->where('s.step', 'PREPAID_TO_CASH')->whereIn('s.status', ['DONE', 'SKIPPED'])->whereNotNull('m.company_id')
            ->where('s.updated_at', '>=', now()->subDays(400))->distinct()->limit($limit)->pluck('m.company_id');
        foreach ($companies as $cid) {
            $subject = DB::table('pt_subjects')->where('company_id', $cid)->first();
            if ($subject === null || DB::table('pt_memberships')->where('subject_id', $subject->id)->whereNotNull('live_key')->exists()) {
                continue;
            }
            try {
                $available = (int) ($this->billing->typedWallets((int) $cid)[$wallet]['available_cents'] ?? 0);
                if ($available <= 0) {
                    continue;
                }
                $this->billing->typedWalletOp('transfer-to-cash', (int) $cid, ['wallet_code' => $wallet, 'amount_cents' => $available,
                    'idempotency_key' => 'ptexit-sweep:'.$cid.':'.Clock::now()->format('Ymd').':'.$available, 'operator_id' => (int) config('partner.system_operator_id', 1),
                    'reason' => '伙伴已全部退出，晚到的预存款退款转入企业余额（D1）']);
                $n++;
            } catch (Throwable $e) {
                Log::info('partner.prepaid_sweep_failed', ['company_id' => $cid, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /** 跑到期的步骤 @return array{done:int, failed:int} */
    public function run(?int $membershipId = null): array
    {
        $stats = ['done' => 0, 'failed' => 0];
        $q = DB::table('pt_exit_settlements')->whereIn('status', ['PENDING', 'FAILED'])->where('due_at', '<=', now());
        if ($membershipId !== null) {
            $q->where('membership_id', $membershipId);
        }
        $ids = $q->distinct()->pluck('membership_id');
        foreach ($ids as $mid) {
            $steps = DB::table('pt_exit_settlements')->where('membership_id', $mid)->whereIn('status', ['PENDING', 'FAILED'])->orderBy('seq')->get();
            foreach ($steps as $step) {
                if (Clock::now()->parse((string) $step->due_at)->isFuture()) {
                    break; // 后面的步骤（含保证金冻结期）还没到
                }
                if (! $this->execute($step)) {
                    $stats['failed']++;
                    break;
                }
                $stats['done']++;
            }
        }

        return $stats;
    }

    private function execute(object $step): bool
    {
        $m = DB::table('pt_memberships')->where('id', $step->membership_id)->first();
        try {
            if ($m === null || $m->company_id === null) {
                $this->finish($step, 'SKIPPED', ['reason' => 'NO_COMPANY']);

                return true;
            }
            $cid = (int) $m->company_id;
            $key = (string) $step->idempotency_key;
            switch ($step->step) {
                case 'END_GRANTS':
                    $this->billing->deleteGrants($cid, GrantsSync::SOURCE, (string) $m->id);
                    $this->finish($step, 'DONE', []);
                    break;
                case 'CLAWBACK_GIFTS':
                    $this->finish($step, 'DONE', $this->gifts->clawback((int) $m->id));
                    break;
                case 'FREEZE_DEPOSIT':
                    $plan = $this->plans->plan((int) $m->plan_id);
                    $wallet = (string) ($plan->deposit_wallet_code ?: config('partner.lifecycle.deposit_wallet'));
                    // X1（R2 P1-5）：金额第一次算好就落库，重试用已存金额
                    $amount = (int) $step->amount_cents;
                    if ($amount <= 0) {
                        $available = (int) ($this->billing->typedWallets($cid)[$wallet]['available_cents'] ?? 0);
                        $amount = min((int) $plan->deposit_required_cents, $available);
                        if ($amount <= 0) {
                            $this->finish($step, 'SKIPPED', ['available_cents' => $available]);
                            break;
                        }
                        $this->remember($step, $amount);
                    }
                    $res = $this->walletOp($step, 'freeze', $cid, ['wallet_code' => $wallet, 'amount_cents' => $amount, 'idempotency_key' => $key, 'operator_id' => (int) config('partner.system_operator_id', 1), 'reason' => '伙伴身份退出，保证金进入冻结期（身份 '.$m->id.'）', 'ref_type' => 'PT_MEMBERSHIP_EXIT', 'ref_id' => (string) $m->id]);
                    $this->finish($step, 'DONE', ['wallet_code' => $wallet, 'billing' => $res], $amount);
                    break;
                case 'PREPAID_TO_CASH':
                    $wallet = (string) config('partner.lifecycle.prepaid_wallet');
                    $amount = (int) $step->amount_cents;
                    if ($amount <= 0) {
                        $amount = (int) ($this->billing->typedWallets($cid)[$wallet]['available_cents'] ?? 0);
                        if ($amount <= 0) {
                            $this->finish($step, 'SKIPPED', ['available_cents' => 0]);
                            break;
                        }
                        $this->remember($step, $amount);
                    }
                    $res = $this->walletOp($step, 'transfer-to-cash', $cid, ['wallet_code' => $wallet, 'amount_cents' => $amount, 'idempotency_key' => $key, 'operator_id' => (int) config('partner.system_operator_id', 1), 'reason' => '伙伴全部身份已退出，预存款转入企业余额（D1）']);
                    $this->finish($step, 'DONE', ['billing' => $res], $amount);
                    break;
                case 'FEE_REFUND':
                    // X1（R2 P1-3）：按计期段各退各的原单；旧数据没有明细时退最新一段
                    $segments = Clock::decode($step->result)['segments'] ?? null;
                    if (! is_array($segments) || $segments === []) {
                        $period = DB::table('pt_membership_periods')->where('membership_id', $m->id)->whereNull('voided_at')->whereNotNull('starts_at')->orderByDesc('ends_at')->first();
                        if ($period === null || str_starts_with((string) $period->order_no, 'FREE-')) {
                            $this->finish($step, 'SKIPPED', ['reason' => 'NO_PAID_PERIOD']);
                            break;
                        }
                        $segments = [['order_no' => (string) $period->order_no, 'amount_cents' => (int) $step->amount_cents, 'legacy' => true]];
                    }
                    $results = [];
                    foreach ($segments as $seg) {
                        $segKey = ! empty($seg['legacy']) ? $key : $key.':'.$seg['order_no'];
                        $results[] = ['order_no' => $seg['order_no'], 'billing' => $this->billing->refundOrder($cid, (string) $seg['order_no'], (int) $seg['amount_cents'], $segKey, '伙伴身份退出，年费按剩余天数退到企业余额')];
                    }
                    $this->finish($step, 'DONE', ['segments' => $segments, 'refunds' => $results]);
                    break;
                case 'DEPOSIT_REFUND':
                    if (! $this->depositRefund($step, $m, $cid, $key)) {
                        return true; // 顺延或转了双人审核：本步不算失败
                    }
                    break;
                default:
                    $this->finish($step, 'SKIPPED', ['reason' => 'UNKNOWN_STEP']);
            }

            return true;
        } catch (Throwable $e) {
            DB::table('pt_exit_settlements')->where('id', $step->id)->update([
                'status' => 'FAILED', 'tries' => $step->tries + 1, 'error' => mb_substr($e->getMessage(), 0, 500),
                'due_at' => now()->addMinutes(min(60, ($step->tries + 1) * 10)), 'updated_at' => now(),
            ]);
            Log::warning('partner.exit_step_failed', ['membership_id' => $step->membership_id, 'step' => $step->step, 'error' => $e->getMessage(), 'code' => $e instanceof PartnerException ? $e->errorCode : null]);

            return false;
        }
    }

    /** 金额先落库（R2 P1-5） */
    private function remember(object $step, int $amount): void
    {
        DB::table('pt_exit_settlements')->where('id', $step->id)->update(['amount_cents' => $amount, 'updated_at' => now()]);
        $step->amount_cents = $amount;
    }

    /**
     * 调 billing 钱包操作。billing 明确业务拒绝（4xx 且不是幂等冲突）说明这个键没被用掉：清掉已存金额，下次按最新余额重算；
     * 超时 / 5xx / 幂等冲突保留已存金额（可能已经在 billing 记账）。
     */
    private function walletOp(object $step, string $op, int $cid, array $body): array
    {
        try {
            return $this->billing->typedWalletOp($op, $cid, $body);
        } catch (PartnerException $e) {
            if ($e->status < 500 && ! in_array($e->errorCode, ['IDEMPOTENCY_CONFLICT', 'DUAL_REVIEW_REQUIRED'], true)) {
                DB::table('pt_exit_settlements')->where('id', $step->id)->update(['amount_cents' => 0, 'updated_at' => now()]);
            }
            throw $e;
        }
    }

    /**
     * DEPOSIT_REFUND（X1：R2 P0-1、P1-4、P1-5）。返回 true = 本步已结束（DONE / SKIPPED）；false = 顺延或已转双人审核。
     */
    private function depositRefund(object $step, object $m, int $cid, string $key): bool
    {
        $frozen = DB::table('pt_exit_settlements')->where('idempotency_key', $this->prefix($m).'FREEZE_DEPOSIT')->where('status', 'DONE')->first();
        $amount = $frozen ? (int) $frozen->amount_cents : 0;
        if ($amount <= 0) {
            $this->finish($step, 'SKIPPED', ['reason' => 'NOTHING_FROZEN']);

            return true;
        }
        $wallet = (string) (Clock::decode($frozen->result)['wallet_code'] ?? config('partner.lifecycle.deposit_wallet'));
        $state = Clock::decode($step->result);
        $sys = (int) config('partner.system_operator_id', 1);
        $subjectLive = DB::table('pt_memberships')->where('subject_id', $m->subject_id)->whereNotNull('live_key')->exists();

        // ① 应缴额推给 billing（退出 / 已退出的身份不计入）；失败抛错重试，否则 EXCESS_ONLY 会按旧应缴额拦
        $required = app(DepositMonitor::class)->requiredCents((int) $m->subject_id);
        $this->billing->putRequirement($cid, $wallet, $required, (int) floor(microtime(true) * 1000));

        // ② 申诉中的违约账单（冻结中）：保证金先不退，顺延一天再看
        $recv = $this->billing->receivables($cid);
        if (! isset($state['unfreeze']) && (int) ($recv['penalties_in_appeal_cents'] ?? 0) > 0) {
            DB::table('pt_exit_settlements')->where('id', $step->id)->update([
                'status' => 'PENDING', 'due_at' => now()->addDay(), 'error' => '有申诉中的违约账单（'.number_format((int) $recv['penalties_in_appeal_cents'] / 100, 2).' 元），保证金暂缓退回', 'updated_at' => now(),
            ]);

            return false;
        }

        // ③ 解冻（固定金额 = 冻结时的金额）
        if (! isset($state['unfreeze'])) {
            $state['unfreeze'] = $this->billing->typedWalletOp('unfreeze', $cid, ['wallet_code' => $wallet, 'amount_cents' => $amount, 'idempotency_key' => $key.':unfreeze', 'operator_id' => $sys, 'reason' => '退出冻结期满']);
            $this->saveState($step, $state);
        }

        // ④ 已执行、还欠着的违约账单：用这笔保证金补缴（退出冻结的目的就是覆盖退出后发现的违约）。每张单只补一次，结果落库
        $state['arrears_paid'] ??= [];
        foreach ((array) ($recv['penalties'] ?? []) as $p) {
            $no = (string) ($p['order_no'] ?? '');
            $due = (int) ($p['arrears_cents'] ?? 0);
            if ($no === '' || ($p['status'] ?? '') !== 'EXECUTED' || $due <= 0 || isset($state['arrears_paid'][$no])) {
                continue;
            }
            $paidSoFar = array_sum(array_map('intval', $state['arrears_paid']));
            if ($due > $amount - $paidSoFar) {
                continue; // 这笔保证金不够整单补缴（billing 不拆单），留给企业自己缴
            }
            try {
                $this->billing->payOrder($cid, $no, ['TYPED:'.$wallet], false);
                $state['arrears_paid'][$no] = $due;
                $this->saveState($step, $state);
            } catch (PartnerException $e) {
                if (! in_array($e->errorCode, ['INSUFFICIENT_BALANCE', 'WALLET_RULE_VIOLATION', 'ORDER_NOT_PAYABLE'], true)) {
                    throw $e;
                }
                Log::info('partner.exit_deposit_arrears_skip', ['order_no' => $no, 'code' => $e->errorCode]);
            }
        }

        // ⑤ 余下的退到企业现金余额（金额落库后不再变）
        if (! isset($state['refund_cents'])) {
            $state['refund_cents'] = max(0, $amount - array_sum(array_map('intval', $state['arrears_paid'])));
            $this->saveState($step, $state);
        }
        $refund = (int) $state['refund_cents'];
        if ($refund <= 0) {
            $this->finish($step, 'DONE', $state, $amount);

            return true;
        }
        $body = ['wallet_code' => $wallet, 'amount_cents' => $refund, 'idempotency_key' => $key.':refund', 'operator_id' => $sys, 'reason' => '伙伴身份退出，保证金冻结期满转入企业余额（Z4）']
            + ($subjectLive ? [] : ['reason_code' => 'EXIT']);
        try {
            $state['refund'] = $this->billing->typedWalletOp('refund-to-cash', $cid, $body);
        } catch (PartnerException $e) {
            if ($e->errorCode !== 'DUAL_REVIEW_REQUIRED') {
                throw $e;
            }
            // 保证金钱包配置了 refund-to-cash 双人（EXIT 一律双人）：转平台双人审核单，审批人即 billing 的 approver（DEPOSIT_REFUND 执行器）
            $reqId = DualReview::system('DEPOSIT_REFUND', 'exit_settlement', (string) $step->id,
                ['settlement_id' => (int) $step->id, 'company_id' => $cid, 'wallet_code' => $wallet, 'amount_cents' => $refund, 'idempotency_key' => $key.':refund', 'reason_code' => $body['reason_code'] ?? null],
                '伙伴退出，保证金冻结期满待退回企业余额（身份 '.$m->id.'）');
            $state['admin_request_id'] = $reqId;
            DB::table('pt_exit_settlements')->where('id', $step->id)->update(['status' => 'REVIEW', 'amount_cents' => $amount, 'result' => json_encode($state, JSON_UNESCAPED_UNICODE), 'error' => null, 'updated_at' => now()]);
            app(Notifier::class)->todo('DEPOSIT_REFUND_REVIEW', 0, null, '待复核：退出保证金退回（身份 '.$m->id.'）', 'platform-manage_partner-list?id='.$m->subject_id, null, 'deposit-refund:'.$step->id);

            return false;
        }
        $this->finish($step, 'DONE', $state, $amount);

        return true;
    }

    private function saveState(object $step, array $state): void
    {
        $json = json_encode($state, JSON_UNESCAPED_UNICODE);
        DB::table('pt_exit_settlements')->where('id', $step->id)->update(['result' => $json, 'updated_at' => now()]);
        $step->result = $json;
    }

    /** DEPOSIT_REFUND 双人审核通过后执行（CoreServiceProvider 注册为执行器）；operator = 系统操作人，approver = 审核人 */
    public function approveDepositRefund(array $p, int $approverId): array
    {
        $step = DB::table('pt_exit_settlements')->where('id', (int) $p['settlement_id'])->first();
        if ($step === null || $step->status !== 'REVIEW') {
            throw PartnerException::stateConflict((string) ($step->status ?? 'NONE'), ['REVIEW']);
        }
        $res = $this->billing->typedWalletOp('refund-to-cash', (int) $p['company_id'], array_filter([
            'wallet_code' => (string) $p['wallet_code'], 'amount_cents' => (int) $p['amount_cents'], 'idempotency_key' => (string) $p['idempotency_key'],
            'operator_id' => (int) config('partner.system_operator_id', 1), 'approver_id' => $approverId, 'reason' => '伙伴身份退出，保证金冻结期满转入企业余额（Z4，双人复核）',
            'reason_code' => $p['reason_code'] ?? null,
        ], static fn ($v) => $v !== null));
        $this->finish($step, 'DONE', Clock::decode($step->result) + ['refund' => $res, 'approver_id' => $approverId]);
        app(Notifier::class)->resolveTodo('deposit-refund:'.$step->id);

        return ['settlement_id' => (int) $step->id, 'refund' => $res];
    }

    private function add(object $m, string $step, int $amount, \DateTimeInterface $due, ?array $result = null): void
    {
        DB::table('pt_exit_settlements')->insertOrIgnore([
            'membership_id' => $m->id,
            'company_id' => $m->company_id,
            'step' => $step,
            'seq' => self::STEPS[$step],
            'amount_cents' => $amount,
            'result' => $result !== null ? json_encode($result, JSON_UNESCAPED_UNICODE) : null,
            'status' => 'PENDING',
            'due_at' => $due,
            'idempotency_key' => $this->prefix($m).$step,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** 每次退出一批键（退出被撤回后再次退出不会撞键） */
    private function prefix(object $m): string
    {
        $ts = $m->exit_started_at ? Clock::now()->parse((string) $m->exit_started_at)->format('YmdHis') : '0';

        return 'ptexit:'.$m->id.':'.$ts.':';
    }

    private function finish(object $step, string $status, array $result, ?int $amount = null): void
    {
        DB::table('pt_exit_settlements')->where('id', $step->id)->update(array_filter([
            'status' => $status, 'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'error' => null, 'done_at' => now(), 'updated_at' => now(),
            'amount_cents' => $amount,
        ], static fn ($v) => $v !== null) + ['error' => null]);
    }
}
