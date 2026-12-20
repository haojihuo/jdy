<?php

namespace App\Billing\Commission;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 伙伴「推广收益」钱包（契约 product/20 V2）：复用类型化钱包结构（wallet_types / typed_wallets / 复式分录带 wallet_code）。
 *
 * 会计性质用 DEPOSIT（「其他应付」，平台欠伙伴的钱）；不可消费、不可充值；随时可提（ANYTIME，退到企业现金余额），
 * 提现一律双人（dual_review WITHDRAW）——走现有流程：partner-service WalletRefunds → 平台双审单 WALLET_REFUND →
 * billing typed-wallets/refund-to-cash（带 approver_id）；企业现金再提到银行走平台「退款」（FinanceService::requestRefund）。
 * 入账：借 PLATFORM_COMMISSION（平台推广佣金支出）贷 TYPED_AVAILABLE[PROMO_EARNINGS]，biz_type = COMMISSION_CREDIT。
 */
final class CommissionWallet
{
    public const CODE = 'PROMO_EARNINGS';

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'scope' => 'PARTNER',
            'rechargeable' => false,
            'recharge_channels' => [],
            'recharge_min_cents' => 0,
            'recharge_max_cents' => 0,
            'withdraw_mode' => 'ANYTIME',
            'withdraw_to' => ['MAIN_CASH'],
            'withdraw_fee_permille' => 0,
            'withdraw_min_interval_days' => 0,
            'transfer_out_to' => ['MAIN_CASH'],
            'transfer_in_from' => [],
            'consumable' => false,
            'payable_order_types' => [],
            'auto_renew_source' => false,
            'freezable' => true,
            'penaltyable' => false,
            'appeal_days' => 0,
            'required_source' => 'NONE',
            'shortfall_action' => 'NONE',
            'shortfall_grace_days' => 0,
            'exit_mode' => 'TO_MAIN_CASH',
            'exit_hold_days' => 0,
            'allow_gift' => false,
            'dual_review' => ['WITHDRAW'],
            'invoice_mode' => 'NONE',
        ];
    }

    public static function seedWalletType(): void
    {
        if (! Schema::hasTable('wallet_types') || DB::table('wallet_types')->where('code', self::CODE)->exists()) {
            return;
        }
        $now = now();
        DB::table('wallet_types')->insert([
            'code' => self::CODE, 'name' => '推广收益',
            'description' => '推广佣金月度账单经平台双人审核后入账（平台应付伙伴的佣金）。不可消费、不可充值；可申请提现到企业现金余额（平台双人复核）。',
            'nature' => 'DEPOSIT', 'rules' => json_encode(self::rules(), JSON_UNESCAPED_UNICODE), 'status' => 1, 'version' => 1, 'sort' => 30,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** 这家企业从推广收益钱包提到现金余额的累计（FinanceService 无原单退款的可退上限要算上它） */
    public static function withdrawnToCash(int $companyId): int
    {
        if (! Schema::hasTable('wallet_entries')) {
            return 0;
        }
        $txns = DB::table('wallet_entries')->where('company_id', $companyId)->where('account', 'TYPED_AVAILABLE')->where('wallet_code', self::code())
            ->where('direction', 'D')->whereIn('biz_type', ['TYPED_REFUND_TO_CASH', 'TYPED_TRANSFER_TO_CASH'])->select('txn_no');

        return (int) DB::table('wallet_entries')->where('company_id', $companyId)->where('account', 'COMPANY_CASH')->where('direction', 'C')
            ->whereIn('txn_no', $txns)->sum('amount_cents');
    }

    public static function code(): string
    {
        return strtoupper((string) config('billing.commission.wallet_code', self::CODE)) ?: self::CODE;
    }
}
