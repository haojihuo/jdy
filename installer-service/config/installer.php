<?php

/*
 * installer-service 配置（契约 product/13 §1、§7；部署键见 server/25-installer-service.sh）。
 */

return [
    'internal_token' => trim((string) env('INSTALLER_INTERNAL_TOKEN', '')),

    // 租户库连接（库名运行时拼：prefix + company_id）
    'tenant' => [
        'host' => env('DB_TENANT_HOST', '127.0.0.1'),
        'port' => (int) env('DB_TENANT_PORT', 3306),
        'username' => env('DB_TENANT_USERNAME', ''),
        'password' => env('DB_TENANT_PASSWORD', ''),
        'prefix' => env('TENANT_DB_PREFIX', 'jdy2_company_'),
        'mongodb_uri' => env('MONGODB_URI', 'mongodb://127.0.0.1:27017'),
        'forms_per_app' => filter_var(env('TENANT_FORMS_PER_APP', false), FILTER_VALIDATE_BOOLEAN),
        'print_per_app' => filter_var(env('TENANT_PRINT_PER_APP', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'center_company_db' => env('CENTER_COMPANY_DB', 'jdy2_newcube_company'),

    // 例："sudo -n /opt/jdy2/bin/jdy2-sandbox-grant"；为空 = 未配置（克隆任务直接失败，不尝试写库）
    'sandbox_grant_command' => trim((string) env('SANDBOX_GRANT_COMMAND', ''), " \"'"),

    'services' => [
        'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
        // XB2（RB2 P1-2）：company / forms / print 三个沙箱撤销口专用口令（四方 .env 同一把，25 / apply-overlay 写入）
        'undo_token' => trim((string) env('INSTALLER_UNDO_TOKEN', '')),
        'company' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
        'forms' => rtrim((string) env('FORMS_SERVICE_URL', 'http://127.0.0.1:9202'), '/'),
        'workflow' => rtrim((string) env('WORKFLOW_SERVICE_URL', 'http://127.0.0.1:9203'), '/'),
        'print' => rtrim((string) env('PRINT_SERVICE_URL', 'http://127.0.0.1:9212'), '/'),
        // W1：沙箱克隆时复制打印模板引用的图片（oss-service 9209，带 X-Company-Id + 服务间口令直连）
        'oss' => rtrim((string) env('OSS_SERVICE_URL', 'http://127.0.0.1:9209'), '/'),
        'timeout' => max(5, (int) env('INSTALLER_UPSTREAM_TIMEOUT', 30)),
    ],

    'worker' => [
        // 单次 installer:work 最长跑多久（cron 包装的 timeout 是 7200 秒，这里留余量）
        'max_seconds' => (int) env('INSTALLER_WORKER_MAX_SECONDS', 6600),
        // RUNNING 超过这么久没心跳 = worker 被杀，按任务类型补偿
        'stale_seconds' => (int) env('INSTALLER_STALE_SECONDS', 7500),
    ],

    // W1：通道 → 同时运行的 worker 名额（市场契约 3.7 / M3 §4.1）。G 的任务都在 sandbox；market / review 由市场注册任务后使用。
    // 市场也可在运行时用 App\Tasks\LaneRegistry::register() 覆盖名额。
    'lanes' => [
        'sandbox' => max(1, (int) env('INSTALLER_LANE_SANDBOX_WORKERS', 1)),
        'review' => max(1, (int) env('INSTALLER_LANE_REVIEW_WORKERS', 1)),
        'market' => max(1, (int) env('INSTALLER_LANE_MARKET_WORKERS', 2)),
    ],

    // W1：建任务后立即在后台拉起该通道的 worker（App\Tasks\Dispatcher）；关掉 = 回到只靠每分钟 cron
    'dispatch' => [
        'enabled' => filter_var(env('INSTALLER_DISPATCH_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'php' => (string) env('INSTALLER_PHP_BINARY', '/usr/bin/php'),
        'log' => (string) env('INSTALLER_DISPATCH_LOG', storage_path('logs/installer-dispatch.log')),
    ],

    // 逻辑包文件存放（只本机可读；包内是客户企业结构，不放 oss）
    'package_dir' => storage_path('app/private/packages'),
];
