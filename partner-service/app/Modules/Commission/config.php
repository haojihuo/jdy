<?php

/*
 * 服务商体系 V2 · N2 推广佣金（partner 侧）。由 CommissionServiceProvider mergeConfigFrom 成 config('commission.*')。
 *   PARTNER_COMMISSION_ENABLED   伙伴端「推广收益」页、平台「推广佣金」菜单与接口（V7：默认开；计提开关在 billing：BILLING_REFERRAL_COMMISSION_ENABLED）
 */
return [
    'enabled' => filter_var(env('PARTNER_COMMISSION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'wallet_code' => strtoupper(trim((string) env('PARTNER_COMMISSION_WALLET', 'PROMO_EARNINGS'))),
];
