<?php

/*
 * 应用市场服务配置，全部来自 .env（部署脚本 26 从 jdy2.conf 的 JDY2_<同名> 写入）。契约见 product/15-应用市场研发契约.md。
 *
 *   MARKET_GATEWAY_TOKEN           入站：网关转发 /api/v1/market/** 时带 X-Market-Gateway-Token
 *   MARKET_INTERNAL_TOKEN          入站：各服务（installer、partner、ai、网关内部口…）调 /api/v1/internal/market/** 带 X-Market-Internal-Token
 *   MARKET_BILLING_CALLBACK_TOKEN  入站：billing 支付 / 关单 / 退款结果回调专用（公共内部口令进不了回调，照 partner X1）
 *   BILLING_MARKET_CALLER_TOKEN    出站：调 billing 市场资金接口（billing.caller:market-service 只认这把）
 *   INSTALLER_MARKET_TOKEN         出站：调 installer /internal/installer/market/**（MI 自己的中间件只认这把）
 *   PARTNER_INTERNAL_TOKEN         出站：调 partner /internal/partner/**（评分事件、义务登记、卖家上下文）
 */

$ids = static fn (string $raw): array => array_values(array_filter(array_map('intval', explode(',', $raw)), static fn (int $v): bool => $v > 0));
$bool = static fn (string $key): bool => filter_var(env($key, false), FILTER_VALIDATE_BOOLEAN);

return [
    'gateway_token' => trim((string) env('MARKET_GATEWAY_TOKEN', '')),
    'internal_token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),
    'billing_callback_token' => trim((string) env('MARKET_BILLING_CALLBACK_TOKEN', '')),

    // 平台企业（和 billing / partner 同值）；平台在订单行上的固定身份（契约 MZ6：经销制，平台是卖方、收款方、开票方）
    'platform_company_ids' => $ids(trim((string) env('MARKET_PLATFORM_COMPANY_IDS', '')) !== '' ? (string) env('MARKET_PLATFORM_COMPANY_IDS') : (string) env('PLATFORM_COMPANY_ID', '1')),
    'platform_seller_id' => 1,
    'platform_invoice_issuer_id' => 1,
    // 系统发起的动作（定时任务、回调）记的操作人
    'system_operator_id' => (int) env('MARKET_SYSTEM_OPERATOR_ID', 0),

    /*
     * 契约 §0.2 功能开关。键 = Features 用的短名；值读同名 .env。
     * 关闭时：写接口 403 FEATURE_DISABLED {feature}；读接口照常；已售的授权、订单、售后、结算不受影响。
     */
    'features' => [
        'market' => $bool('MARKET_ENABLED'),
        'partner_listing' => $bool('MARKET_PARTNER_LISTING_ENABLED'),
        'subscription' => $bool('MARKET_SUBSCRIPTION_ENABLED'),
        'upgrade_merge' => $bool('MARKET_UPGRADE_MERGE_ENABLED'),
        'auto_renew' => $bool('MARKET_AUTO_RENEW_ENABLED'),
        'service_products' => $bool('MARKET_SERVICE_PRODUCTS_ENABLED'),
        'service_standalone' => $bool('MARKET_SERVICE_STANDALONE_ENABLED'),
        'solution_bundle' => $bool('MARKET_SOLUTION_BUNDLE_ENABLED'),
        'joint_bundle' => $bool('MARKET_JOINT_BUNDLE_ENABLED'),
        'addon_bundle' => $bool('MARKET_ADDON_BUNDLE_ENABLED'),
        'curated_subsidy' => $bool('MARKET_CURATED_SUBSIDY_ENABLED'),
        'cart' => $bool('MARKET_CART_ENABLED'),
        'flash_sale' => $bool('MARKET_FLASH_SALE_ENABLED'),
        'paid_promotion' => $bool('MARKET_PAID_PROMOTION_ENABLED'),
        'self_apply' => $bool('MARKET_SELF_APPLY_ENABLED'),
        'qa' => $bool('MARKET_QA_ENABLED'),
        'objects_batch2' => $bool('MARKET_OBJECTS_BATCH2_ENABLED'),
        'coupon' => $bool('MARKET_COUPON_ENABLED'),
        'quote' => $bool('MARKET_QUOTE_ENABLED'),
        'regional_pricing' => $bool('MARKET_REGIONAL_PRICING_ENABLED'),
        'marketplace' => $bool('MARKET_MARKETPLACE_ENABLED'),
        'edition_gift_partner' => $bool('MARKET_EDITION_GIFT_PARTNER_ENABLED'),
        'review_enter_sandbox' => $bool('MARKET_REVIEW_ENTER_SANDBOX'),
    ],
    // 运行时闸门三档（off / shadow / on），网关自己读它的 .env；这里只用于 license_enforce 派发与 menu-context 下发
    'license_enforce' => in_array($v = strtolower(trim((string) env('MARKET_LICENSE_ENFORCE', 'off'))), ['off', 'shadow', 'on'], true) ? $v : 'off',

    // ---- 出站 ----
    'billing' => [
        'url' => rtrim((string) env('BILLING_URL', 'http://127.0.0.1:9225'), '/'),
        'token' => trim((string) env('BILLING_MARKET_CALLER_TOKEN', '')),
        'timeout' => max(1, (int) env('BILLING_TIMEOUT', 8)),
    ],
    'partner' => [
        'url' => rtrim((string) env('PARTNER_URL', 'http://127.0.0.1:9229'), '/'),
        'token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),
        'timeout' => max(1, (int) env('PARTNER_TIMEOUT', 5)),
        'seller_cache_seconds' => 60,
    ],
    'installer' => [
        'url' => rtrim((string) env('INSTALLER_URL', 'http://127.0.0.1:9227'), '/'),
        'token' => trim((string) env('INSTALLER_MARKET_TOKEN', '')),
        'timeout' => max(1, (int) env('INSTALLER_TIMEOUT', 15)),
    ],
    // 网关内部口 cache-bust（MG.md §4）：直连 127.0.0.1:8081，口令 X-Market-Internal-Token = MARKET_INTERNAL_TOKEN，不带反代头
    'gateway' => [
        'url' => rtrim((string) env('MARKET_GATEWAY_INTERNAL_URL', 'http://127.0.0.1:8081'), '/'),
        'timeout' => 3,
    ],
    'notify' => [
        // crontab 内部单人站内信（同 partner）；为空 = 只落库待办，不外发
        'inbox_url' => trim((string) env('MARKET_NOTIFY_INBOX_URL', '')),
        'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
        'timeout' => max(1, (int) env('MARKET_NOTIFY_TIMEOUT', 5)),
        'max_tries' => 3,
    ],
    // 财务权限（10 D8）：超管一定有；企业管理员问 billing（MH 的 finance-check 口），问不到按「没有」处理
    'finance_cache_seconds' => 60,

    // ---- 交易（M1 §3.3 §3.8）----
    'trade' => [
        'submit_token_minutes' => 30,
        'pay_timeout_minutes' => 30,             // 余额 / 在线支付；billing 侧是 BILLING_MARKET_ORDER_TTL_MINUTES
        // 选了对公转账后订单保留几天。真正的期限以 billing 的 expires_at 为准（billing 同名键），这里只用于页面文字和兜底，两边要配一样
        'transfer_keep_days' => max(1, (int) env('BILLING_TRANSFER_TTL_DAYS', 7)),
        'unpaid_install_refund_days' => 7,      // 未安装 7 天内自助全额退（M1 §5.2）
        'quality_days' => 15,                    // 交付后 15 天内可提质量售后
        'managed_noreason_days' => 7,            // 托管模式安装后 7 天内无理由退一次
        'auto_confirm_hours' => 72,              // 安装成功 72 小时自动确认交付
        'default_after_sale_days' => 7,
        'install_retry_minutes' => [1, 5, 30],
        'install_fail_refund_hours' => 48,
        // 「安装中」多少分钟没动静就去问 installer 要结果；只自动处理最近几天的，更早的用 market:install-reconcile 人工处理
        'install_watch_minutes' => max(2, (int) env('MARKET_INSTALL_WATCH_MINUTES', 10)),
        'install_watch_days' => max(1, (int) env('MARKET_INSTALL_WATCH_DAYS', 3)),
        'install_remind_days' => [1, 3, 7],
        'purchase_request_days' => 7,
        'cart_max_lines' => 20,
        'review_close_days' => 90,
    ],
    // ---- 授权（契约 K6 K15 C3）----
    'license' => [
        'grace_days' => 7,
        'readonly_days' => 30,
        'retention_days' => 180,
        'trial_frozen_days' => 15,
        'install_token_minutes' => 30,
        'update_months' => 12,
        'max_instances' => 1,
        'copy_convert_before_days' => 30,        // K7：到期前 30 天转永久副本
        'renew_remind_days' => [30, 7, 1, 0],
        // 自动续费：到期前几天提醒 / 几天扣款、提醒后至少隔几小时才扣、失败隔多久再试、最多试几次；条款文字改了就换 terms_version
        'auto_renew' => ['remind_days' => 7, 'charge_days' => 3, 'min_notice_hours' => 24, 'retry_hours' => 24, 'max_attempts' => 3, 'terms_version' => '2026-12'],
    ],
    // 组合硬线（14 §0 三条 + K2）：默认实现用这里的值，MB 的定价引擎按规则覆盖
    'bundle' => [
        'discount_max_pct' => (int) env('MARKET_BUNDLE_DISCOUNT_MAX_PCT', 40),
    ],
    // 售后（K5）：先行赔付单笔上限 = 订单实付（不另设金额）
    'rate' => ['api' => 300, 'internal' => 12000],
    'menu_cache_seconds' => 60,
];
