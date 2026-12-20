<?php

/*
 * LG4 汇聚器（log:sync）配置。契约 product/23 X1；设计 product/admin-plan/A3 §3 LG4。
 * 来源白名单在 ops/sync-sources.json（同一份也给 root 的授权脚本用）；这里只放开关和节奏。
 * 只读账号 jdy2_log_reader：只对白名单表的白名单列有 SELECT（server/31-log-service.sh 建号，34-log-digest.sh grants 逐表授权）。
 */
return [
    // 没配只读账号口令 = 不汇聚（log:sync 直接跳过，不报错）
    'enabled' => filter_var(env('LOG_SYNC_ENABLED', true), FILTER_VALIDATE_BOOL),
    'connection' => env('LOG_SYNC_CONNECTION', 'log_reader'),
    'spec' => env('LOG_SYNC_SPEC', base_path('ops/sync-sources.json')),
    'db_prefix' => env('LOG_SYNC_DB_PREFIX', 'jdy2_'),
    // 这些库永远不读（hardsys 不碰；bridge 不用；日志库自己不读自己）
    'deny_db_re' => '/^jdy2_(log|hardsys|hs_.*|bridge)$/',

    // 每批条数、每个来源每轮最多几批、每轮总时长（秒；cron 每分钟一轮）
    'batch' => (int) env('LOG_SYNC_BATCH', 500),
    'max_batches' => (int) env('LOG_SYNC_MAX_BATCHES', 10),
    'budget_seconds' => (int) env('LOG_SYNC_BUDGET_SECONDS', 45),
    // settle=time：只取 time 列早于这么多秒前的行（自增号先占后提交时不漏）
    'settle_seconds' => (int) env('LOG_SYNC_SETTLE_SECONDS', 30),
    // 平台企业（D3）：审计里 actor_company_id = 它 → side=platform
    'platform_company_id' => (int) env('JDY2_PLATFORM_COMPANY_ID', 1),
];
