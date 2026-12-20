<?php

/*
| overlay 各 Bridge Provider 的配置（overlay 新增文件，审计修复 2026-12，A 包）。
|
| 原来这些值是各 Provider 在 register() 里直接 env() 读的。网关一旦执行 `php artisan config:cache`，
| 框架就不再加载 .env，Provider 里的 env() 全部取到缺省值：服务地址还凑巧对，口令和开关全丢。
| 现在统一放到这个配置文件里（配置文件里的 env() 会在 config:cache 时求值并写进缓存），
| Provider 只做一件事：把这里的值并进 config('atomic.*')，所以所有读 config('atomic.xxx') 的代码都不用改。
|
| .env 键名、缺省值、取值的规整方式（trim / rtrim / 布尔解析）与原来逐项相同。数组的键就是 atomic 下的键名。
*/

$bool = static fn (string $key, bool $default): bool => filter_var(env($key, $default), FILTER_VALIDATE_BOOL);

$mpEnvVersion = env('MP_ENV_VERSION', 'release');
$mpTemplates = json_decode((string) env('MP_SUBSCRIBE_TEMPLATES', '{}'), true);

return [
    // AiBridgeServiceProvider
    'ai_url' => rtrim((string) env('ATOMIC_AI_URL', 'http://127.0.0.1:9213'), '/'),
    'ai_internal_token' => (string) env('AI_INTERNAL_TOKEN', ''),
    'ai_hide_managed' => $bool('AI_HIDE_MANAGED_FROM_CUBE', true),
    'ai_tools_menu_inject' => $bool('AI_TOOLS_MENU_INJECT', true),

    // WebOfficeBridgeServiceProvider
    'weboffice_url' => rtrim((string) env('ATOMIC_WEBOFFICE_URL', 'http://127.0.0.1:9214'), '/'),

    // SurveyBridgeServiceProvider
    'survey_url' => rtrim((string) env('ATOMIC_SURVEY_URL', 'http://127.0.0.1:9215'), '/'),
    'survey_menu_inject' => $bool('SURVEY_MENU_INJECT', true),

    // HardsysBridgeServiceProvider
    'hardsys_url' => rtrim((string) env('ATOMIC_HARDSYS_URL', 'http://127.0.0.1:9301'), '/'),
    'hardsys_bridge_token' => (string) env('HS_BRIDGE_TOKEN', ''),
    'hardsys_menu_inject' => $bool('HS_MENU_INJECT', true),

    // DocgenBridgeServiceProvider（入站口令的新键 DOCGEN_GATEWAY_TOKEN 及回退在 config/jdy2_guard.php）
    'docgen_url' => rtrim((string) env('ATOMIC_DOCGEN_URL', 'http://127.0.0.1:9223'), '/'),
    'docgen_internal_token' => trim((string) env('DOCGEN_INTERNAL_TOKEN', '')),

    // PageBridgeServiceProvider（自定义页面 page-service）
    'page_url' => rtrim((string) env('ATOMIC_PAGE_URL', 'http://127.0.0.1:9224'), '/'),
    'page_internal_token' => trim((string) env('PAGE_INTERNAL_TOKEN', '')),

    // PlanCenterBridgeServiceProvider
    'plan_center_menu_inject' => $bool('PLAN_CENTER_MENU_INJECT', true),
    'plan_center_contact' => trim((string) env('PLAN_CENTER_CONTACT', '')),
    'bridge_url' => rtrim(trim((string) env('ATOMIC_BRIDGE_URL', '')), '/'),
    'bridge_internal_token' => trim((string) env('BRIDGE_INTERNAL_TOKEN', '')),
    'bridge_plan_lock_enforce' => $bool('BRIDGE_PLAN_LOCK_ENFORCE', true),

    // BillingBridgeServiceProvider（套餐 · 钱包 · 支付，billing-service 127.0.0.1:9225；契约 product/10 §1、§2）
    //   BILLING_GATEWAY_TOKEN：网关 → billing 的企业端 / 平台端 / 支付回调转发口令（请求头 X-Billing-Gateway-Token）；为空时转发一律 503。
    //   BILLING_INTERNAL_TOKEN：网关读权益快照（功能开关中间件）用的内部口令（X-Billing-Internal-Token）；为空时功能开关不拦（fail-open）。
    //   BILLING_ENFORCE：总开关。false 时网关不做功能开关拦截（转发照常）。
    'billing_url' => rtrim(trim((string) env('ATOMIC_BILLING_URL', 'http://127.0.0.1:9225')), '/'),
    'billing_gateway_token' => trim((string) env('BILLING_GATEWAY_TOKEN', '')),
    'billing_internal_token' => trim((string) env('BILLING_INTERNAL_TOKEN', '')),
    'billing_enforce' => $bool('BILLING_ENFORCE', true),

    // PartnerBridgeServiceProvider（合作伙伴 partner-service 127.0.0.1:9229；契约 product/13 §1、§2、§6，I 包）
    //   PARTNER_GATEWAY_TOKEN：网关 → partner 的企业端 / 平台端转发口令（X-Partner-Gateway-Token）；为空时转发一律 503。
    //   PARTNER_INTERNAL_TOKEN：网关调 partner 内部接口（menu-context、活跃打点）的口令（X-Partner-Internal-Token）；
    //                           为空时菜单只下发「服务商 → 名录」、不打点。
    //   PARTNER_DELEGATION_ENABLED：委托开关（apply-overlay.sh 按审计强制开关核过才写 true）。false 时菜单里不下发任何委托页。
    //   PARTNER_MENU_INJECT / PARTNER_ACTIVITY_PING：菜单注入、每日活跃打点的总开关（出问题时临时关掉用）。
    'partner_url' => rtrim(trim((string) env('ATOMIC_PARTNER_URL', 'http://127.0.0.1:9229')), '/'),
    'partner_gateway_token' => trim((string) env('PARTNER_GATEWAY_TOKEN', '')),
    'partner_internal_token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),
    'partner_delegation_enabled' => $bool('PARTNER_DELEGATION_ENABLED', false),
    'partner_menu_inject' => $bool('PARTNER_MENU_INJECT', true),
    'partner_activity_ping' => $bool('PARTNER_ACTIVITY_PING', true),
    // 关联识别信号的盐（K 包）：打点时带 ip_hash / ua_hash = SHA-256(盐|kind|原文)，不传明文。为空 = 不带哈希（未加盐的 IP 哈希可被穷举还原）
    'partner_signal_salt' => trim((string) env('PARTNER_SIGNAL_SALT', '')),

    // MpBridgeServiceProvider
    'mp_appid' => trim((string) env('MP_APPID', '')),
    'mp_appsecret' => trim((string) env('MP_APPSECRET', '')),
    'mp_env_version' => in_array($mpEnvVersion, ['release', 'trial', 'develop'], true) ? (string) $mpEnvVersion : 'release',
    'mp_subscribe_templates' => is_array($mpTemplates)
        ? array_filter(array_map(static fn ($v) => is_string($v) ? trim($v) : '', $mpTemplates), static fn ($v) => $v !== '')
        : [],
];
