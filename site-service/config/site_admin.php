<?php

/*
 * 企业官网 S5：平台后台 + 内容开通 + 内容安全（契约 product/28 §1 S5；交接单 product/site-handoff/S5.md）。
 * 全部来自 .env（38-site-service.sh 从 jdy2.conf 写；没写时用这里的缺省）。不放任何密钥的明文缺省值。
 */

return [
    // ------------------------------------------------------------------ 双审 / 2FA（Y1 写法，复用不另造）
    // 写操作 L3（下线 / 恢复发起与复核、代客调整）要 2FA：网关验过时带 X-Ops-Verified: 1 + X-Ops-Verify-Token（S1 桥透传），
    // 否则本服务拿 X-Ops-Verify-Token 去 ops-service 内部口核验；都不行 → 428 OPS_STEP_UP_REQUIRED；ops-service 没配 → 503（fail-closed）。
    'require_2fa' => filter_var(env('SITE_ADMIN_REQUIRE_2FA', true), FILTER_VALIDATE_BOOL),
    'ops_url' => rtrim((string) env('SITE_OPS_URL', 'http://127.0.0.1:9222'), '/'),
    'ops_internal_token' => trim((string) env('SITE_OPS_INTERNAL_TOKEN', '')),
    // 待复核的下线 / 恢复单多久作废（小时）
    'change_ttl_hours' => max(1, (int) env('SITE_ADMIN_CHANGE_TTL_HOURS', 72)),

    // ------------------------------------------------------------------ 代客调整：客户授权
    // FD7 起用 Q3 的官网授权（site_delegate_grants，grantee_type = platform_staff；客户在「官网 → 代建授权」授予 / 撤销），
    // 不再问 custops 的 Y3 只读授权。require_grant=false 只允许在开发环境用（页面会显示黄色提示）；
    // SITE_DELEGATE_ENABLED=false 或表没迁 → 不能代客调整（fail-closed）。下面两项 custops_* 已不用，保留键名免得旧 .env 报错。
    'assist_require_grant' => filter_var(env('SITE_ADMIN_ASSIST_REQUIRE_GRANT', true), FILTER_VALIDATE_BOOL),
    'custops_url' => rtrim((string) env('SITE_CUSTOPS_URL', 'http://127.0.0.1:9232'), '/'),
    'custops_gateway_token' => trim((string) env('SITE_CUSTOPS_GATEWAY_TOKEN', '')),

    // ------------------------------------------------------------------ 内容安全（发布前检查）
    'safety_enabled' => filter_var(env('SITE_SAFETY_ENABLED', true), FILTER_VALIDATE_BOOL),
    // 外链：review_unknown = 白名单以外的外部链接都转人工（缺省）；deny_only = 只拦黑名单；off = 不查外链
    'safety_link_mode' => in_array(env('SITE_SAFETY_LINK_MODE', 'review_unknown'), ['review_unknown', 'deny_only', 'off'], true)
        ? (string) env('SITE_SAFETY_LINK_MODE', 'review_unknown') : 'review_unknown',
    // 平台自己的域名（统计代码、平台图库等）永远放行；逗号分隔
    'safety_trusted_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('SITE_SAFETY_TRUSTED_HOSTS', ''))))),
    'safety_max_hits' => 200,
    // 单测里缺省不挂（S1 / S2 的发布测试配置里有示例外链，不该被内容安全拦）；SiteAdmin 测试自己打开
    'safety_in_tests' => false,

    // ------------------------------------------------------------------ 内容开通（5 张表单）
    // 开通官网（SiteCreated 事件）后自动建「官网内容」应用 + 5 张表单；false = 只能在企业端手动点「一键创建」或选已有表单
    'content_auto_provision' => filter_var(env('SITE_CONTENT_AUTO_PROVISION', true), FILTER_VALIDATE_BOOL),
    // 单测里默认不自动建（避免误打到本机真实的 company / forms 服务）；SiteAdmin 测试用 Http::fake 时打开
    'content_provision_in_tests' => false,
    'content_app_name' => (string) env('SITE_CONTENT_APP_NAME', '官网内容'),
    // 调 company-service / forms-service 现有接口用的服务间口令（与 ai-service 同一把 INTERNAL_SERVICE_TOKEN）
    'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    'atomic_timeout' => max(5, (int) env('SITE_CONTENT_TIMEOUT', 30)),
];
