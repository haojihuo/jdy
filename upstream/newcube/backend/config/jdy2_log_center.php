<?php

/*
 * 平台后台 X2（overlay 新增文件）：日志中心网关桥 —— /api/v1/platform/logs*（平台端）与 /api/v1/tenant/logs*（企业端）。
 * 契约 product/23 X2、E3 / E5；设计 product/admin-plan/A3 §2.5 / §2.6；log-service 查询 API 见 product/admin-handoff/W1-ingest接口.md §5。
 *
 * .env 键：
 *   ATOMIC_LOG_URL        log-service 地址（与 W1 的 jdy2_log.url 同一个键，server/31 已写）
 *   LOG_GATEWAY_TOKEN     网关 → log-service 查询口令（= jdy2.conf 的 JDY2_LOG_GATEWAY_TOKEN；需在 31 里补写进网关 .env，见 X2 交接单）。
 *                         没配 → 接口 503 LOG_UNAVAILABLE、菜单不下发（不会不带口令去调）。
 *   LOG_CENTER_UI_ENABLED 平台端 + 企业端日志页总开关，缺省 true；false = 接口 404、菜单不下发。
 *   LOG_CENTER_TENANT_ENABLED 企业端（安全 → 日志、我的登录记录）单独开关，缺省 true。
 *   LOG_CENTER_FULL_EDITIONS  权益快照里没有 f_operation_log 功能键时，哪些版本算「完整版」（逗号分隔，缺省 BASIC,PRO,FLAGSHIP,INTERNAL）。
 *   JDY2_LOG_EXPORT_MAX_ROWS  单次导出行数上限（缺省 10000，最多 100000；log-service 每页 100、每人每分钟 120 次查询）。
 */
$bool = static fn (string $key, bool $default): bool => filter_var(env($key, $default ? 'true' : 'false'), FILTER_VALIDATE_BOOL);
$csv = static fn (string $v): array => array_values(array_filter(array_map(static fn ($s) => strtoupper(trim((string) $s)), explode(',', $v)), static fn ($s) => $s !== ''));

return [
    'enabled' => $bool('LOG_CENTER_UI_ENABLED', true),
    'url' => rtrim(trim((string) env('ATOMIC_LOG_URL', 'http://127.0.0.1:9231')), '/'),
    'gateway_token' => trim((string) env('LOG_GATEWAY_TOKEN', '')),
    'timeout' => 15,

    // 企业端（E5）：登录日志免费看最近 basic_days 天；完整版（operationLog 权益）可回看 full_days 天，并开放操作日志 / 平台操作记录 / 导出
    'tenant' => [
        'enabled' => $bool('LOG_CENTER_TENANT_ENABLED', true),
        'basic_days' => 7,
        'full_days' => 90,
        // billing 权益快照的功能键（billing 目录里加了这个 FEATURE 计量项就以它为准）
        'feature_key' => 'f_operation_log',
        'full_editions' => $csv((string) env('LOG_CENTER_FULL_EDITIONS', 'BASIC,PRO,FLAGSHIP,INTERNAL')),
    ],

    // 异步导出（A3 §2.5：L2 敏感操作，要填原因；写审计；文件 24 小时后过期；带导出人 / 导出时间水印列）
    'export' => [
        'dir' => (string) env('JDY2_LOG_EXPORT_DIR', ''),
        'max_rows' => max(100, min(100000, (int) env('JDY2_LOG_EXPORT_MAX_ROWS', 10000))),
        'page_size' => 100,
        'ttl_hours' => 24,
        'max_active_per_user' => 2,
        // 任务卡在 pending / running 超过这么多秒，查状态时自动再拉起一次（网关没有常驻队列，靠请求结束后的 terminating 回调跑）
        'stale_seconds' => 120,
    ],
];
