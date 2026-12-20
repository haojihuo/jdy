<?php

namespace App\Billing\Support;

/**
 * 复式记账科目（§6）。企业的三个科目是平台对企业的负债：贷方增加、借方减少；
 * 平台科目只用来让每笔流水借贷平衡，余额不缓存。
 */
final class Accounts
{
    public const CASH = 'COMPANY_CASH';
    public const GIFT = 'COMPANY_GIFT';
    public const FROZEN = 'COMPANY_FROZEN';
    public const REVENUE = 'PLATFORM_REVENUE';
    public const CLEARING = 'PLATFORM_CLEARING';
    public const IN_TRANSIT = 'CHANNEL_IN_TRANSIT';
    public const ADJUSTMENT = 'ADJUSTMENT';

    // ---- 类型化钱包（合作伙伴体系，product/13 H3）----
    // 企业科目，配合 wallet_entries.wallet_code 用：PREPAID 的 TYPED_AVAILABLE = 企业预存款，DEPOSIT 的 TYPED_AVAILABLE = 企业保证金，
    // DEPOSIT 的 TYPED_FROZEN = 保证金冻结；TYPED_GIFT = 类型化钱包的赠送子余额（只能消费，不能转出）。
    public const TYPED_AVAILABLE = 'TYPED_AVAILABLE';
    public const TYPED_GIFT = 'TYPED_GIFT';
    public const TYPED_FROZEN = 'TYPED_FROZEN';
    // 平台科目：违约金收入（违约账单、保证金扣罚）
    public const PENALTY_INCOME = 'PLATFORM_PENALTY_INCOME';
    // 平台科目：应付伙伴货款（应用市场经销制，M2 §5）。线下对公付款不进钱包账；只有「结算款抵销转预存款 / 保证金」
    // （借 本科目 贷 伙伴的类型化钱包）和「欠款扣保证金」（借 伙伴保证金 贷 本科目）在这里留痕，对账按它核
    public const PARTNER_PAYABLE = 'PLATFORM_PARTNER_PAYABLE';
    // 平台科目：推广佣金支出（服务商体系 V2 · N2）。月度账单双审后「借 本科目 贷 伙伴推广收益钱包」，追偿不在钱包账里动
    public const COMMISSION = 'PLATFORM_COMMISSION';

    /** 类型化钱包科目 => typed_wallets 表里的缓存列（必须带 wallet_code） */
    public const TYPED = [
        self::TYPED_AVAILABLE => 'available_cents',
        self::TYPED_GIFT => 'gift_cents',
        self::TYPED_FROZEN => 'frozen_cents',
    ];

    /** 企业科目 => wallets 表里的缓存列 */
    public const COMPANY = [
        self::CASH => 'cash_cents',
        self::GIFT => 'gift_cents',
        self::FROZEN => 'frozen_cents',
    ];

    public const ALL = [
        self::CASH, self::GIFT, self::FROZEN, self::REVENUE, self::CLEARING, self::IN_TRANSIT, self::ADJUSTMENT,
        self::TYPED_AVAILABLE, self::TYPED_GIFT, self::TYPED_FROZEN, self::PENALTY_INCOME, self::PARTNER_PAYABLE, self::COMMISSION,
    ];

    /** 1 分 = 10,000 微元 */
    public const MICROS_PER_CENT = 10000;
}
