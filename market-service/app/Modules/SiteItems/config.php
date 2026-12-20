<?php

/*
 * Q1 · 官网素材商品（契约 product/29 §1 Q1、J1–J4、J7）。由 SiteItemsServiceProvider 合并为 config('market_site_items.*')，
 * 并把 enabled 写进 config('market.features.site_items')（Features / feature:site_items 中间件用）。
 *
 *   MARKET_SITE_ITEMS_ENABLED      默认 true：服务商上传官网素材包 / 平台种子命令；关闭时写接口 403 FEATURE_DISABLED，读与已售授权照常
 *   MARKET_SITE_PACKAGE_DISK       包存储盘（config/filesystems.php 的盘名，默认 local = storage/app/private；接 OSS 时配 s3 兼容盘）
 *   SITE_INTERNAL_URL              site-service 内部地址（默认 http://127.0.0.1:9233）
 *   SITE_KIT_INTERNAL_TOKEN        调 Q2 校验 / 预览口的口令（X-Internal-Service-Token）；空 = 用 INTERNAL_SERVICE_TOKEN（= JDY2_INTERNAL_SERVICE_TOKEN，Q2-包格式 §7.1）
 *   SITE_KIT_BASE_PATH             Q2 内部口前缀，默认 /api/v1/internal/site/kit（Q2-包格式 §7）
 *   SITE_KIT_STUB_WHEN_MISSING     Q2 没部署（接口 404）时是否只用本地规则放行并打 KIT_STUB 标记，默认 true；false = 一律等 Q2
 *   SITE_KIT_MODE                  auto（默认：调 Q2，接口不存在按上一条处理）/ stub（不调 Q2，只用本地规则，打 KIT_STUB；联调前本地开发用）
 */

return [
    'enabled' => filter_var(env('MARKET_SITE_ITEMS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'disk' => (string) env('MARKET_SITE_PACKAGE_DISK', 'local'),
    'dir' => 'site-packages',
    'max_bytes' => 5 * 1024 * 1024,          // J3 包大小 ≤ 5MB
    'max_unpacked_bytes' => 12 * 1024 * 1024, // 解压后上限（防压缩炸弹；与 Q2-包格式 §1 一致）
    'max_entries' => 64,                       // 文件数（与 Q2-包格式 §1 一致）
    'max_ratio' => 100,                       // 单文件压缩比上限
    'official_themes' => ['steady-blue', 'clean-white', 'tech-dark'], // 审核预览用的三套官方主题（S2）
    'preview_cache_seconds' => 600,
    'site' => [
        'url' => rtrim((string) env('SITE_INTERNAL_URL', 'http://127.0.0.1:9233'), '/'),
        'token' => trim((string) env('SITE_KIT_INTERNAL_TOKEN', '')),
        'base' => '/'.trim((string) env('SITE_KIT_BASE_PATH', '/api/v1/internal/site/kit'), '/'),
        'timeout' => max(1, (int) env('SITE_KIT_TIMEOUT', 20)),
        'mode' => in_array($m = strtolower(trim((string) env('SITE_KIT_MODE', 'auto'))), ['auto', 'stub'], true) ? $m : 'auto',
        'stub_when_missing' => filter_var(env('SITE_KIT_STUB_WHEN_MISSING', true), FILTER_VALIDATE_BOOLEAN),
    ],
    // 平台行为属性白名单（J2）：模板里 data-jdy-* 只能是这些（及其 data-jdy-<名>-<参数> 子属性）
    'behaviors' => ['carousel', 'tabs', 'accordion', 'lightbox'],
];
