<?php

/*
 * 企业官网 site-service 配置（S1 维护；契约 product/28 H1–H10，约定 product/site-handoff/S1-接口.md）。
 * 全部来自 .env（38-site-service.sh 从 jdy2.conf 写）。S4 / S5 自己的配置放 config/site_ai.php、config/site_admin.php。
 */

$ids = static fn (string $v): array => array_values(array_filter(array_map('intval', explode(',', $v)), static fn (int $i): bool => $i > 0));

return [
    // H9 开关
    'enabled' => filter_var(env('SITE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'ai_enabled' => filter_var(env('SITE_AI_ENABLED', true), FILTER_VALIDATE_BOOL),
    'public_form_enabled' => filter_var(env('SITE_PUBLIC_FORM_ENABLED', true), FILTER_VALIDATE_BOOL),

    // 网关 → 本服务口令（X-Site-Gateway-Token）。为空 = 企业端 / 平台端接口一律 403
    'gateway_token' => trim((string) env('SITE_GATEWAY_TOKEN', '')),
    'platform_company_ids' => $ids((string) (env('SITE_PLATFORM_COMPANY_IDS') ?: env('PLATFORM_COMPANY_ID', '1'))) ?: [1],

    // 附件地址签名的钥匙（和 oss-service、网关同一个，由 40 脚本从 JDY2_OSS_RAW_TOKEN 推出来写入）；空 = 不签，文件服务切到强制后官网图片会打不开
    'file_link_key' => trim((string) env('JDY2_OSS_LINK_KEY', '')),

    // H1 访问地址
    'base_domain' => strtolower(trim((string) env('SITE_BASE_DOMAIN', ''), " .\t")),
    'public_base' => rtrim((string) env('SITE_PUBLIC_BASE', ''), '/'),
    'path_prefix' => '/site',
    'preview_prefix' => '/site-preview',
    'api_prefix' => '/site-api/v1',

    // H6 发布
    'publish_root' => rtrim((string) env('SITE_PUBLISH_ROOT', '/opt/jdy2/site-publish'), '/'),
    'keep_versions' => max(3, (int) env('SITE_KEEP_VERSIONS', 20)),
    'max_detail_items' => 200,

    // 目录：区块、主题（多个根，后面的同名覆盖前面的；测试里加 fixture 目录）
    'section_paths' => [resource_path('sections')],
    'theme_paths' => [resource_path('themes')],

    // 平台服务（只读 + 现有实例创建接口）
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'forms_url' => rtrim((string) env('FORMS_SERVICE_URL', 'http://127.0.0.1:9202'), '/'),
    'http_timeout' => max(1, (int) env('SITE_HTTP_TIMEOUT', 10)),
    'level_cache_seconds' => max(0, (int) env('SITE_LEVEL_CACHE', 60)),

    // slug：3–32 位小写字母数字和 -，平台保留词
    'slug_reserved' => [
        'www', 'api', 'admin', 'site', 'sites', 'site-api', 'site-preview', 'preview', 'static', 'assets', 'media', 'cdn', 'img', 'mail',
        'smtp', 'ftp', 'ns1', 'ns2', 'm', 'h5', 'app', 'apps', 'cloud', 'jdy', 'jdy2', 'platform', 'ops', 'root', 'system', 'test', 'dev',
        'staging', 'demo', 'login', 'register', 'help', 'support', 'docs', 'blog', 'news', 'official', 'gov', 'police', 'pay', 'bank',
        'wallet', 'billing', 'partner', 'market', 'store', 'shop', 'account', 'user', 'users', 'console', 'dashboard', 'status', 'www2',
        'pg', 'hs', 'qr', 'qrstudio', 'wps', 'crontab', 'mqtt', 'bridge-api', 'zhenyin', 'jianji', 'survey', 's', 'null', 'undefined',
    ],
    'slug_redirect_days' => 30,

    // 限额
    'max_config_bytes' => 512 * 1024,
    'max_pages' => 50,
    'max_sections_per_page' => 40,
    'preview_ttl' => 600,

    // 素材
    'asset_max_bytes' => 10 * 1024 * 1024,
    'asset_widths' => [480, 960, 1600],
    'asset_max_per_site' => 2000,

    // 公开接口（H6 / 27 §9）
    'lead_rate_per_minute' => max(1, (int) env('SITE_LEAD_RATE', 3)),
    'lead_rate_per_day' => max(1, (int) env('SITE_LEAD_DAILY_PER_IP', 20)),
    'lead_daily_limit_default' => 200,
    'lead_min_seconds' => 2,
    'visit_rate_per_minute' => 60,
    'items_rate_per_minute' => 60,

    // 内容源 5 分钟增量重渲（H8）、维护检查
    'refresh_minutes' => 5,
];
