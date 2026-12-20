<?php

namespace App\Billing;

use App\Billing\Support\Accounts;
use Illuminate\Support\Facades\DB;

/**
 * 按量结算（billing:settle 每分钟）：把钱包上累计的应付微元按整分扣掉，先赠送金后现金，记到平台收入，余数结转。
 * 余额扣到 0 还有应付：停掉这家企业的余额续用（后续请求返回 INSUFFICIENT_BALANCE），提醒超管；充值入账后自动恢复。
 * 对账不平被冻结（auto_deduct_frozen）的企业跳过。
 */
class SettleService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly CompanyRegistry $companies,
        private readonly AlertService $alerts,
    ) {}

    public function settleAll(int $limit = 1000): int
    {
        $n = 0;
        $ids = DB::table('wallets')->where('overage_pending_micros', '>=', Accounts::MICROS_PER_CENT)->orderBy('id')->limit($limit)->pluck('company_id');
        foreach ($ids as $cid) {
            if ($this->settle((int) $cid) > 0) {
                $n++;
            }
        }

        return $n;
    }

    /** 结算一家，返回扣掉的分数 */
    public function settle(int $companyId): int
    {
        $settings = $this->companies->settings($companyId);
        if ($settings->auto_deduct_frozen) {
            return 0;
        }

        $taken = DB::transaction(function () use ($companyId) {
            $this->wallets->lock($companyId);
            // 过期的赠送金先扣回（复核 P2-2），结算只能用还有效的
            $this->wallets->expireGifts($companyId);
            $w = $this->wallets->lockedQuery($companyId)->first();
            $due = intdiv((int) $w->overage_pending_micros, Accounts::MICROS_PER_CENT);
            if ($due <= 0) {
                return [0, 0];
            }
            $gift = min((int) $w->gift_cents, $due);
            $cash = min((int) $w->cash_cents, $due - $gift);
            $total = $gift + $cash;
            if ($total > 0) {
                $this->wallets->post($companyId, 'OVERAGE', null, 'overage:'.$companyId.':'.$w->overage_settled_micros.':'.$total, [
                    [Accounts::GIFT, 'D', $gift],
                    [Accounts::CASH, 'D', $cash],
                    [Accounts::REVENUE, 'C', $total],
                ], '按量续用结算');
                DB::table('wallets')->where('company_id', $companyId)->update([
                    'overage_pending_micros' => (int) $w->overage_pending_micros - $total * Accounts::MICROS_PER_CENT,
                    'overage_settled_micros' => (int) $w->overage_settled_micros + $total * Accounts::MICROS_PER_CENT,
                    'updated_at' => now(),
                ]);
            }

            return [$total, $due - $total];
        });
        [$total, $unpaid] = $taken;

        if ($unpaid > 0) {
            $this->suspend($companyId, $unpaid);
        }
        $this->lowBalanceCheck($companyId);

        return $total;
    }

    private function suspend(int $companyId, int $unpaidCents): void
    {
        DB::table('company_settings')->where('company_id', $companyId)->where('overage_suspended', false)
            ->update(['overage_suspended' => true, 'updated_at' => now()]);
        // 每天最多提醒一次
        $this->alerts->raise($companyId, 'WARN', 'OVERAGE_SUSPENDED', '余额不足，已暂停余额续用',
            '还有 '.number_format($unpaidCents / 100, 2).' 元按量费用未扣，充值后自动恢复。',
            ['unpaid_cents' => $unpaidCents], 'overage-suspended:'.$companyId.':'.now()->format('Ymd'));
    }

    /**
     * 充值 / 调增入账后调用：先把欠的按量费用扣了，扣清就恢复续用。
     */
    public function afterCredit(int $companyId): void
    {
        $this->settle($companyId);
        $w = $this->wallets->get($companyId);
        if ((int) $w->overage_pending_micros < Accounts::MICROS_PER_CENT) {
            DB::table('company_settings')->where('company_id', $companyId)->where('overage_suspended', true)
                ->update(['overage_suspended' => false, 'updated_at' => now()]);
        }
    }

    public function lowBalanceCheck(int $companyId): void
    {
        $settings = $this->companies->settings($companyId);
        if ($settings->overage_mode !== 'BALANCE') {
            return;
        }
        $w = $this->wallets->get($companyId);
        $balance = (int) $w->cash_cents + (int) $w->gift_cents;
        $threshold = $this->companies->lowBalanceCents($settings);
        if ($threshold > 0 && $balance < $threshold) {
            $this->alerts->raise($companyId, 'WARN', 'LOW_BALANCE', '余额低于提醒金额',
                '当前余额 '.number_format($balance / 100, 2).' 元。',
                ['balance_cents' => $balance, 'threshold_cents' => $threshold], 'low-balance:'.$companyId.':'.now()->format('Ymd'));
        }
    }
}
