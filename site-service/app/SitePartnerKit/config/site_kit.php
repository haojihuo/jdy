<?php

/*
 * Q2 服务商素材工具（Partner Kit）配置。契约 product/29 §1 Q2 + J2/J3/J7；格式 product/site-handoff/Q2-包格式.md。
 *
 * 由 SitePartnerKitServiceProvider::register() 用 mergeConfigFrom 合并成 config('site_kit')（config:cache 时一并缓存），
 * 不放进 S1 维护的 config/ 目录（白名单）。值全部来自本服务 .env；38-site-service.sh 需要「只加行」写入下面几个变量（见 Q2.md）。
 */

return [
    // J7：false → 工作台 / 内部接口 503；已安装的服务商区块、主题照常渲染
    'enabled' => filter_var(env('SITE_PARTNER_KIT_ENABLED', true), FILTER_VALIDATE_BOOL),

    // 入站内部口令：Q1（market）调 /api/v1/internal/site/kit/*，头 X-Internal-Service-Token（= jdy2.conf JDY2_INTERNAL_SERVICE_TOKEN）
    'internal_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),

    // 出站：partner-service 卖家上下文（判断当前企业是不是正常状态的服务商）
    'partner_url' => rtrim((string) env('PARTNER_URL', 'http://127.0.0.1:9229'), '/'),
    'partner_token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),
    'partner_cache_seconds' => 60,

    // 出站：market-service（Q1）提交上架
    'market_url' => rtrim((string) env('MARKET_URL', 'http://127.0.0.1:9226'), '/'),
    'market_token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),
    'http_timeout' => max(1, (int) env('SITE_KIT_HTTP_TIMEOUT', 8)),

    // 冻结的版本包、已安装目录（渲染器读）、预览临时目录
    'storage_root' => rtrim((string) env('SITE_KIT_STORAGE', storage_path('app/site-kit')), '/'),

    // 包限制（Q2-包格式 §1）
    'max_zip_bytes' => 5 * 1024 * 1024,
    'max_request_bytes' => 8 * 1024 * 1024,
    'max_unzipped_bytes' => 12 * 1024 * 1024,
    'max_files' => 64,
    'max_images' => 40,
    'max_ratio' => 100,

    // 工作台：每个服务商最多几个包
    'max_packages_per_partner' => 100,
];
