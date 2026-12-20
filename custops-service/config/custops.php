<?php

/*
| custops-service 配置（客户中心，契约 product/22 W2、字段契约 product/admin-handoff/C0-customer-stats契约.md）。
| 只放键名和缺省值，口令一律从 .env 读（由 server/32-custops-service.sh 从 jdy2.conf 写入），这里不放任何口令值。
*/

$int = static function (string $key, int $default, int $min = 0): int {
    $v = env($key);

    return is_numeric($v) ? max($min, (int) $v) : $default;
};
$float = static function (string $key, float $default, float $min = 0.1): float {
    $v = env($key);

    return is_numeric($v) ? max($min, (float) $v) : $default;
};
$src = static function (string $name, string $defaultUrl, string $prefix, bool $inventory, array $definitions = [], array $extraHeaders = []): array {
    $up = strtoupper($name);
    if ($prefix === '/api/v1/internal') {
        // 上游 7 个服务（company / users / forms / workflow / print / datafactory / oss）
        $extraHeaders += ['X-Internal-Service-Token' => trim((string) env("CS_SRC_{$up}_TOKEN", ''))];
    }

    return [
        // URL 为空 = 不接入（页签区块显示「未接入」）；部署脚本按端口写，测试里用假地址
        'url' => rtrim(trim((string) env("CS_SRC_{$up}_URL", $defaultUrl)), '/'),
        'prefix' => $prefix,
        'inventory' => $inventory,
        // 只读定义：kind => 相对 customer-stats/{cid}/ 的路径模板（{id} 为定义号）
        'definitions' => $definitions,
        // 除统计口令外还要带的头；值为空 = 该源未接入。统计口令才是 customer-stats 的鉴权，这些只是为了过各服务原有的全局 / 分组守卫：
        //   上游 7 个服务：全局「先带后验」守卫（INTERNAL_TOKEN_ENFORCE 打开后缺 X-Internal-Service-Token 一律 403）；
        //   ai：internal 路由组另挂 RequireInternalToken（RouteCoverageTest 要求）
        'extra_headers' => $extraHeaders,
    ];
};

return [
    // 网关 → custops 的口令（X-Custops-Gateway-Token）；空 = 一律 403
    'gateway_token' => trim((string) env('CUSTOPS_GATEWAY_TOKEN', '')),

    // X3 / 契约 23 E4：各服务 customer-stats 只认这把独立口令（jdy2.conf JDY2_CUSTOMER_STATS_TOKEN，32 写入 CS_CUSTOMER_STATS_TOKEN）。
    // 只有 custops 与 16 个源服务持有，网关绝不持有、也绝不转发（网关出站中间件会剥掉这个头）。为空 = 所有源都「未接入」。
    'stats_token' => trim((string) env('CS_CUSTOMER_STATS_TOKEN', '')),
    'stats_header' => 'X-Customer-Stats-Token',

    // 平台企业号（默认隐藏）
    'platform_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('CS_PLATFORM_COMPANY_IDS', '1'))))),

    'rate_per_minute' => $int('CS_RATE_PER_MINUTE', 240, 10),

    // 扇出：契约「单服务 2s 超时」。夜间快照与实时页签分开配，缺省都是 2s / 连接 0.5s
    'http' => [
        'connect_timeout' => $float('CS_HTTP_CONNECT_TIMEOUT', 0.5),
        'timeout' => $float('CS_HTTP_TIMEOUT', 2.0),
        'snapshot_timeout' => $float('CS_SNAPSHOT_TIMEOUT', 2.0),
        // 定义查看可能是较大的 JSON（≤2MB），单独放宽
        'definition_timeout' => $float('CS_DEFINITION_TIMEOUT', 3.0),
    ],

    // 熔断：连续失败 fail_threshold 次 → 打开 open_seconds 秒（期间直接跳过）；到期后放一次试探（half_open），成功即关闭
    'circuit' => [
        'fail_threshold' => $int('CS_CIRCUIT_FAILS', 5, 1),
        'open_seconds' => $int('CS_CIRCUIT_OPEN_SECONDS', 60, 5),
    ],

    'snapshot' => [
        // 一批多少家企业（customer-stats 批量上限 200）
        'batch' => min(200, $int('CS_SNAPSHOT_BATCH', 200, 1)),
        // 单家刷新的节流（秒）
        'refresh_throttle' => $int('CS_REFRESH_THROTTLE', 30, 0),
        // cs_metric_daily 保留天数
        'metric_keep_days' => $int('CS_METRIC_KEEP_DAYS', 400, 30),
    ],

    // 审计（契约 D2；X3 起按契约 23 E1 走 jdy-log-client：地址 / 口令 / 来源名见 config/jdy_log.php 与 .env 的 LOG_SERVICE_URL、LOG_INTERNAL_TOKEN）。
    // 这里只剩本地 cs_audit_outbox 的参数：每次补交多少行、已交出的行保留几天（「平台操作记录」页签读它）
    'log' => [
        'batch' => min(500, $int('LOG_BATCH', 200, 1)),
        'keep_days' => $int('CS_AUDIT_KEEP_DAYS', 90, 7),
    ],

    // 评分规则 v1 的缺省值（A2 §3.3）。上线后以 cs_score_rules 里「生效」的版本为准（规则版本页改、双人复核后生效，X3）；
    // 这里只在库里还没有规则（迁移前 / 表不可用）时兜底，并作为 v1 的初值写进库。完整键见 app/Scoring/RuleSet.php。
    'score' => [
        'version' => 1,
        'weights' => ['A' => 0.35, 'U' => 0.25, 'B' => 0.15, 'P' => 0.15, 'E' => 0.10],
        'active_days_full' => 20,      // 活跃天数 30d 到这个数记满分
        'active_rate_full' => 0.5,     // 活跃率（MAU / 成员数）到这个数记满分
        'forms_full' => 10,            // 搭建广度：表单数到这个数记满分
        'systems_full' => 3,
        // 规则改动后立即按快照里的原始数据重算（不扇出）的企业数上限；超过就等夜间快照
        'rescore_limit' => $int('CS_RESCORE_LIMIT', 5000, 0),
        // cs_health_daily 保留天数
        'health_keep_days' => $int('CS_HEALTH_KEEP_DAYS', 400, 30),
    ],

    // 数据源（C0 §2）。键 = data.service。口令一律是上面的 stats_token（X-Customer-Stats-Token），E4 起不再用各服务的内部口令
    'sources' => [
        'company' => $src('company', 'http://127.0.0.1:9207', '/api/v1/internal', true, [
            'dashboard' => 'columns/{id}', 'aggregate' => 'columns/{id}',
        ]),
        'users' => $src('users', 'http://127.0.0.1:9206', '/api/v1/internal', true),
        'forms' => $src('forms', 'http://127.0.0.1:9202', '/api/v1/internal', true, [
            'form_schema' => 'forms/{id}/schema',
        ]),
        'workflow' => $src('workflow', 'http://127.0.0.1:9203', '/api/v1/internal', true, [
            'flow' => 'flows/{id}',
        ]),
        'print' => $src('print', 'http://127.0.0.1:9212', '/api/v1/internal', true, [
            'print_template' => 'templates/{id}',
        ]),
        'datafactory' => $src('datafactory', 'http://127.0.0.1:9210', '/api/v1/internal', true, [
            'df_flow' => 'flows/{id}',
        ]),
        'oss' => $src('oss', 'http://127.0.0.1:9209', '/api/v1/internal', false),
        'billing' => $src('billing', 'http://127.0.0.1:9225', '/api/v1/internal/billing', true),
        'partner' => $src('partner', 'http://127.0.0.1:9229', '/api/v1/internal/partner', true),
        'market' => $src('market', 'http://127.0.0.1:9226', '/api/v1/internal/market', true),
        'installer' => $src('installer', 'http://127.0.0.1:9227', '/api/v1/internal/installer', true),
        // ai 的 internal 路由组（RouteCoverageTest 要求）另挂 RequireInternalToken：再带 X-Ai-Internal-Token（CS_SRC_AI_TOKEN）
        'ai' => $src('ai', 'http://127.0.0.1:9213', '/api/v1/ai/internal', true, [], ['X-Ai-Internal-Token' => trim((string) env('CS_SRC_AI_TOKEN', ''))]),
        'page' => $src('page', 'http://127.0.0.1:9224', '/api/v1/internal/page', true, [
            'page' => 'pages/{id}',
        ]),
        'survey' => $src('survey', 'http://127.0.0.1:9215', '/api/v1/internal/survey', true),
        'docgen' => $src('docgen', 'http://127.0.0.1:9223', '/api/v1/internal/docgen', true),
        'weboffice' => $src('weboffice', 'http://127.0.0.1:9214', '/api/v1/internal/weboffice', false),
    ],
];
