<?php

/*
 * 日志中心（log-service）配置。契约：product/22-平台后台第一波研发契约.md D2 / D4 / D5；设计：product/admin-plan/A3-日志中心.md §2.3 / §2.5。
 * 口令只从 .env 读（部署脚本 server/31-log-service.sh 从 jdy2.conf 写入），这里不放任何值。
 */
return [
    // 各服务 → log-service 写入口（POST /api/v1/internal/log/ingest）的口令：头 X-Log-Internal-Token。jdy2.conf 的 JDY2_LOG_INTERNAL_TOKEN
    // X1（E4）起它是「共享口令」：只在 shared_token_mode=compat 时有效，且不能自称保留名（见 reserved_sources）和已有专属口令的来源。
    'internal_token' => (string) env('LOG_INTERNAL_TOKEN', ''),

    // X1（E4）：来源专属口令（口令 → 来源 绑定，X-Service-Name 不能冒充）。.env 里只放口令的 sha256，不放原值：
    //   LOG_SOURCE_TOKENS=gateway:<sha256hex>,log-digest:<sha256hex>
    // 由 server/31-log-service.sh 从 jdy2.conf 的 JDY2_LOG_TOKEN_<来源>（来源名大写、- 换 _）算出来写入。
    'source_tokens' => (static function (): array {
        $out = [];
        foreach (explode(',', (string) env('LOG_SOURCE_TOKENS', '')) as $pair) {
            $pair = trim($pair);
            if (preg_match('/^([a-z0-9][a-z0-9._-]{1,47}):([a-f0-9]{64})$/', $pair, $m)) {
                $out[$m[2]] = $m[1];
            }
        }

        return $out;
    })(),
    // compat：共享口令照收（过渡期，各服务脚本还没改用专属口令）；off：只认专属口令
    'shared_token_mode' => in_array(env('LOG_SHARED_TOKEN_MODE', 'compat'), ['compat', 'off'], true) ? (string) env('LOG_SHARED_TOKEN_MODE', 'compat') : 'compat',
    // 共享口令不能自称的来源：固定保留名 + 「log-」「sync.」开头（日志中心自己和汇聚器用）+ 已有专属口令的来源
    'reserved_sources' => ['gateway', 'log-service', 'log-digest', 'log-sync', 'log-maint'],
    'reserved_prefixes' => ['log-', 'sync.'],
    // 只有这些来源能写系统运行类记录（digest / job / health）
    'system_sources' => ['log-digest'],

    // LG5：root 的 log-digest 写的「最近 N 行」脱敏快照目录（0750 root:nginx，文件 0640）。只读这里，绝不读原始日志
    'logtail_dir' => (string) env('LOG_TAIL_DIR', '/opt/jdy2/run/logtail'),

    // LG8：月分区改由 root 维护（运行账号没有 ALTER）。没收回 ALTER 的老部署可设 true 让本服务自己每天补
    'partitions_in_app' => filter_var(env('LOG_PARTITIONS_IN_APP', false), FILTER_VALIDATE_BOOL),
    // 网关 → log-service 查询接口（/api/v1/log/admin/*）的口令：头 X-Log-Gateway-Token。jdy2.conf 的 JDY2_LOG_GATEWAY_TOKEN
    'gateway_token' => (string) env('LOG_GATEWAY_TOKEN', ''),

    // 账号检索用的 HMAC 密钥（与网关 .env 的 LOG_HASH_KEY 同值，jdy2.conf 的 JDY2_LOG_HASH_KEY）：
    // 网关存 account_hash = HMAC(规范化账号)，平台按账号查登录日志时本服务用同一把算出来比对。没配 = 不能按账号查。
    'hash_key' => (string) env('LOG_HASH_KEY', ''),

    // D5：库里一律存 UTC（APP_TIMEZONE=UTC），查询结果按这个时区展示
    'display_timezone' => (string) env('LOG_DISPLAY_TIMEZONE', 'Asia/Shanghai'),

    // D2：单批最多条数
    'max_batch' => 500,
    // 请求体上限（字节）：500 条 × 每条十几个短字段，1MB 足够；超过直接 413
    'max_body_bytes' => (int) env('LOG_INGEST_MAX_BYTES', 2 * 1024 * 1024),
    // 记录时间的合理范围：太老的（导入历史）允许，未来超过这么多秒的拒收（来源时钟错了）
    'max_future_seconds' => 86400,

    // 查询（A3 §2.5）：默认最近 N 天，单次最多跨 M 天；每页上限
    'query' => [
        'default_days' => 7,
        'max_days' => 90,
        'max_per_page' => 100,
    ],

    // 失败登录爆破（LG3）：窗口内同一 IP / 同一账号失败次数达到阈值，写一条 security_events（同一窗口只写一次）
    'bruteforce' => [
        'window_minutes' => (int) env('LOG_BF_WINDOW_MINUTES', 10),
        'ip_threshold' => (int) env('LOG_BF_IP_THRESHOLD', 20),
        'account_threshold' => (int) env('LOG_BF_ACCOUNT_THRESHOLD', 5),
    ],

    // 按月分区（MySQL 才做）：提前建好几个月的分区
    'partition_months_ahead' => (int) env('LOG_PARTITION_MONTHS_AHEAD', 3),

    // Y5 / F6：日志哈希链（App\Log\LogChain）。被链住的表在写入同一事务里追加 log_chain；每日锚点 + 链节归档写库外目录（backup.sh 带走）。
    //   目录要运行账号可写（31-log-service.sh 或手工：install -d -o nginx -g nginx -m 750 /opt/jdy2/log-chain/{anchors,archive}）
    'chain' => [
        'enabled' => filter_var(env('LOG_CHAIN_ENABLED', true), FILTER_VALIDATE_BOOL),
        'tables' => ['audit_logs', 'login_logs', 'security_events'],
        'lock_wait' => 10,
        // 正文行按保留期删掉后，链节还在：早于这么多天的「行不见了」算 pruned 不算 missing（审计 / 登录保留 12 个月，留一个月余量）
        'prune_ok_after_days' => (int) env('LOG_CHAIN_PRUNE_OK_AFTER_DAYS', 330),
        'anchor_dir' => (string) env('LOG_CHAIN_ANCHOR_DIR', '/opt/jdy2/log-chain/anchors'),
        'archive_dir' => (string) env('LOG_CHAIN_ARCHIVE_DIR', '/opt/jdy2/log-chain/archive'),
    ],
];
