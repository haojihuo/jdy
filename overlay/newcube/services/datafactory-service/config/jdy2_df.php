<?php

/*
 * jdy2 审计修复（D 包）：datafactory-service 的 overlay 配置（新增文件，框架按文件名自动加载为 config('jdy2_df.*')）。
 * 放成配置文件而不是在 Provider 里读 env()：这样 config:cache 之后这些键仍然有效。
 * 各项含义见 App\Providers\Jdy2DataFactoryGuardServiceProvider 的头注释；值由 apply-overlay.sh 写进 .env。
 */

$hostGuard = strtolower(trim((string) env('DF_EXTERNAL_HOST_GUARD', 'enforce')));

return [
    // 契约 2.1：服务间口令与强制开关（开关关 = 缺口令只记日志）
    'internal_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    'internal_token_enforce' => filter_var(env('INTERNAL_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),

    // 探针（tenant/self-crud-probe）和数据源调试接口（data-sources/test）：缺省关 = 一律 404，带不带内部口令都一样
    'debug_routes_enabled' => filter_var(env('DF_DEBUG_ROUTES_ENABLED', false), FILTER_VALIDATE_BOOL),

    // 外部数据库连接：enforce / log / off；白名单是逗号分隔的主机名 / IP / CIDR
    'external_host_guard' => in_array($hostGuard, ['enforce', 'log', 'off'], true) ? $hostGuard : 'enforce',
    'external_host_allowlist' => array_values(array_filter(array_map(
        static fn (string $v): string => strtolower(trim($v)),
        explode(',', (string) env('DF_EXTERNAL_HOST_ALLOWLIST', ''))
    ))),
    'external_min_port' => max(1, (int) env('DF_EXTERNAL_MIN_PORT', 1024)),
    'external_connect_timeout' => max(1, (int) env('DF_EXTERNAL_CONNECT_TIMEOUT', 5)),
    'connection_test_per_minute' => max(1, (int) env('DF_CONNECTION_TEST_PER_MINUTE', 20)),

    // 公共空间的 app_id：数据工厂页面（VITE_DF_APP_ID）和 AI 搭建（DF_APP_ID）固定用的那个，三处要一致
    'shared_app_id' => max(1, (int) env('DF_SHARED_APP_ID', 1)),
    // XL：公共空间里没用到任何表单的东西（空白流、上传的文件、外部连接）只给建的人和企业超管。
    // 会让现在能用的一部分管理员看不到，所以缺省关（老样子：有数据工厂菜单的管理员都能用）
    'shared_owner_guard' => filter_var(env('DF_SHARED_OWNER_GUARD', false), FILTER_VALIDATE_BOOL),

    // 定时刷新最小间隔（分钟）
    'schedule_min_minutes' => max(1, (int) env('DF_SCHEDULE_MIN_MINUTES', 5)),
    // 公式长度 / 括号嵌套深度上限
    'formula_max_length' => max(100, (int) env('DF_FORMULA_MAX_LENGTH', 4000)),
    'formula_max_depth' => max(4, (int) env('DF_FORMULA_MAX_DEPTH', 32)),
    // 运行记录多久没有心跳视为进程已死（秒）；0 = 不自愈
    'run_stale_seconds' => max(0, (int) env('DF_RUN_STALE_SECONDS', 900)),
    // 画布草稿体积上限（KB）
    'draft_max_kb' => max(16, (int) env('DF_DRAFT_MAX_KB', 2048)),
    // true 才允许 CRON_SYNC_ENABLED 模式（该模式会把用户登录凭据转发给外部 cron 服务，Z-153）
    'cron_sync_allow_user_token' => filter_var(env('DF_CRON_SYNC_ALLOW_USER_TOKEN', false), FILTER_VALIDATE_BOOL),
    // 公式里 NOW()、自定义 cron 表达式按这个时区理解（Z-113）
    'business_timezone' => trim((string) env('BUSINESS_TIMEZONE', 'Asia/Shanghai')) ?: 'Asia/Shanghai',
];
