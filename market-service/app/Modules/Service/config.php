<?php

/*
 * MS2（服务与交易扩展）的模块配置，由 ServiceServiceProvider 合并为 config('market_ms2.*')。
 * 功能开关仍用契约 §0.2 的 config('market.features.*')；这里只放时限与上限（M1 §3.7 §3.8、M2 §3.2 §5.4、14 §0.2）。
 * 「试装」（总控补充）的开关 MARKET_DEMO_TRIAL_ENABLED 由 Trial 模块并进 market.features.demo_trial（默认关）。
 */

return [
    'service' => [
        'accept_hours' => 48,            // 伙伴接单时限，超时全额自动退（M1 §3.7）
        'auto_accept_days' => 7,         // 里程碑提交后买家 7 天不处理自动验收
        'terminate_reply_days' => 7,     // 一方申请终止，对方几天不答复就转平台介入
        'remind_before_hours' => 24,     // 接单超时、自动验收前多少小时提醒一次
        'stalled_days' => 14,            // 已接单 / 服务中多少天没动静就提醒两边
        'reject_limit' => 3,             // 同一里程碑驳回 ≥ 3 次转平台介入
        'settle_after_days' => 3,        // 里程碑验收后多久可结算（M2 §5.4：验收 + 3 天；商品另设售后期时取大）
        'draft_retry_minutes' => 60,     // 委托开关关着（待开通）时多久重试一次生成委托草稿
        'delegation_types' => ['build_new', 'modify', 'data'],
    ],
    'joint' => [
        'min_parties' => 2,
        'max_parties' => 4,
        'pause_days' => 14,              // 任一方退出 → 组合暂停 14 天，期满未替换则下架（M2 §3.2）
    ],
    'quote' => [
        'request_days' => 30,            // 需求单有效期
        'max_valid_days' => 30,          // 报价有效期上限
        'max_open_per_company' => 20,
    ],
    'promotion' => [
        'max_boost_bp' => 1500,          // 加权上限 15%（契约 §0.2）
        'max_per_page' => 3,             // 每页最多 3 个推广
        'max_days' => 30,
        'pay_timeout_minutes' => 30,
    ],
    // Q3（契约 29 J5）：「官网建设」服务的识别类目（Q1 建类目，Q1 SiteTypes：back.site_build / front.website.build；也认 mkt_products.service_kind = site_build）
    'site_build' => [
        'category_codes' => array_values(array_filter(array_map('trim', explode(',', (string) env('MARKET_SITE_BUILD_CATEGORIES', 'back.site_build,front.website.build'))))),
    ],
    'trial' => [
        'enabled' => filter_var(env('MARKET_DEMO_TRIAL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'hours' => 72,                   // 演示环境 72 小时自动销毁（总控补充）
        'max_active_per_company' => 2,
        'max_per_product_30d' => 2,
    ],
];
