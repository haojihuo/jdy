<?php

/*
 * Q3 代建站与授权（契约 product/29 §0 J5 / J7、§1 Q3 行；交接单 product/site-handoff/Q3.md）。
 * 由 SiteDelegateServiceProvider 合并为 config('site_delegate.*')（放模块目录里：config/ 归 S1 维护，不在 Q3 白名单）。
 * 全部来自 .env（总控在 38-site-service.sh / jdy2.conf 里只加键）；不放任何密钥的明文缺省值。
 *
 * 安全口径（J7）：代建授权**不依赖** JDY2_PARTNER_DELEGATION_ENABLED（那个总开关管整套「影子成员 + 委托 token」搭建委托），
 * 只受 SITE_DELEGATE_ENABLED 控制；代建身份只能出现在网关 /api/v1/website-delegate/{grant}/* → 本服务 /api/v1/website/*，
 * 服务商手里始终是自己企业的登录 token，没有任何能访问客户表单 / 数据 / 组织的凭证。
 */
return [
    // J7：默认 true。false → 网关不转发、本服务对带代建头的请求一律 403，企业端授权页只读（已有授权一并失效）
    'enabled' => filter_var(env('SITE_DELEGATE_ENABLED', true), FILTER_VALIDATE_BOOL),

    // 授权期限（J5：≤ 30 天可续）
    'max_days' => 30,
    'default_days' => 14,
    // 同一企业同时生效的代建授权上限（不同服务商）
    'max_active_per_company' => 3,

    // 网关签名时间窗（秒）：X-Site-Delegate-Ts 与本机时间差超过这个就拒（防重放）
    'signature_window' => 300,

    // 代建身份能走的 /api/v1/website/<第一段>（默认拒绝：S1–S5 以后新加的路由不会自动对代建开放）
    // 写法：段 => 允许的方法；'*' = 全部（GET HEAD POST PUT PATCH DELETE）。更细的拦截在 PathPolicy 里写死（slug、unpublish、rollback、publish）
    'allow_segments' => [
        'site' => '*',
        'slug-check' => 'GET',
        'pages' => '*',
        'pages-order' => '*',
        'catalog' => 'GET',
        'preview' => '*',
        'publish' => '*',
        'versions' => '*',
        'assets' => '*',
        'library' => 'GET',   // 平台素材库（product/50）：只读
        'sources' => '*',
        'overview' => 'GET',
        'stats' => 'GET',
        'review' => 'GET',
        // Q5 主题与区块市场（routes/site-market.php：v1/website/market/*）：浏览已购、编辑器可加的区块、试穿、应用到站点
        'market' => '*',
        // 未列出的（S5 content/* 内容表单绑定与候选表单列表、以后新加的段）一律不对代建开放
    ],
    // 额外放行的段（逗号分隔，'段:方法|方法'，如 "foo:GET,bar:*"），联调时总控用，不改代码
    'extra_segments' => (string) env('SITE_DELEGATE_EXTRA_SEGMENTS', ''),
    // AI 起稿 / 改写会扣**客户**的 AI 点：默认不对代建开放（客户自己在官网后台用）
    'allow_ai' => filter_var(env('SITE_DELEGATE_ALLOW_AI', false), FILTER_VALIDATE_BOOL),

    // 服务商身份核验：partner-service GET /api/v1/internal/partner/entitlements/{company_id}
    // （服务商企业必须是伙伴主体、主体没被拉黑 / 终止、至少一个生效身份）。没配 / 不通 → 拒绝（fail-closed）
    'partner_url' => rtrim((string) env('ATOMIC_PARTNER_URL', 'http://127.0.0.1:9229'), '/'),
    'partner_internal_token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),
    'partner_cache_seconds' => max(0, (int) env('SITE_DELEGATE_PARTNER_CACHE', 60)),
    // 只在开发 / 测试里关：false = 不问 partner-service（页面会显示黄色提示）
    'require_partner_check' => filter_var(env('SITE_DELEGATE_REQUIRE_PARTNER_CHECK', true), FILTER_VALIDATE_BOOL),

    // 「官网建设」服务单：market-service GET /api/v1/internal/market/site-build/work-orders?company_id=（Q3 在 market Service 模块里加的内部口）
    'market_url' => rtrim((string) env('ATOMIC_MARKET_URL', 'http://127.0.0.1:9226'), '/'),
    'market_internal_token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),

    'http_timeout' => max(1, (int) env('SITE_DELEGATE_HTTP_TIMEOUT', 4)),

    // 访问记录保留天数（客户在「授权管理」里查看；审计另进 log-service，保留按日志中心口径）
    'access_log_days' => max(30, (int) env('SITE_DELEGATE_ACCESS_LOG_DAYS', 180)),
    // 待确认的发布申请多久自动作废（天）
    'publish_request_days' => 7,
];
