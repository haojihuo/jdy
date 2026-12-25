<?php

/*
 * jdy2/log-client 配置（服务提供者 mergeConfigFrom 进来；想改就在宿主服务 config/jdy_log.php 覆盖，或写 .env）。
 * 值只从 .env 读：部署脚本从 jdy2.conf 写 LOG_SERVICE_URL / LOG_INTERNAL_TOKEN（JDY2_LOG_INTERNAL_TOKEN）。
 */
return [
    // LOG_CENTER_ENABLED=false：record() 直接返回 false，什么都不写（契约 D8 默认 true）
    'enabled' => filter_var(env('LOG_CENTER_ENABLED', true), FILTER_VALIDATE_BOOL),
    'url' => rtrim((string) env('LOG_SERVICE_URL', 'http://127.0.0.1:9231'), '/'),
    'token' => (string) env('LOG_INTERNAL_TOKEN', ''),
    // 记登录日志时（login 带原始 account）算 account_hash 用的 HMAC 密钥（= jdy2.conf 的 JDY2_LOG_HASH_KEY）；不记登录可以不配
    'hash_key' => (string) env('LOG_HASH_KEY', ''),
    // X-Service-Name（= log-service 里这批记录的 source）；不填用 APP_NAME 去掉 jdy2- 前缀后的小写串
    'service' => (string) env('LOG_SERVICE_NAME', ''),
    'timeout' => (int) env('LOG_CLIENT_TIMEOUT', 5),
    // 单批条数（log-service 上限 500）
    'batch' => 500,
    // 每次 flush 最多处理多少条（cron 每分钟一次）
    'flush_limit' => (int) env('LOG_CLIENT_FLUSH_LIMIT', 5000),
    // 投不出去的记录最多留几天（超过就丢弃并记 error 日志）
    'max_age_days' => (int) env('LOG_CLIENT_MAX_AGE_DAYS', 7),
    // outbox 表所在连接（null = 默认连接）和表名
    'connection' => env('LOG_OUTBOX_CONNECTION') ?: null,
    'table' => 'jdy_log_outbox',
    // outbox 表写不进去时（库挂了、表没建）落到这个文件（JSON 行），下次 flush 先把它搬回表里 / 直接投
    'fallback_file' => env('LOG_CLIENT_FALLBACK_FILE') ?: null,
    // 是否把 jdy-log:flush 登记进宿主的 schedule（宿主有 schedule:run 的 cron 才有用；没有就单独加 cron 行）
    'schedule' => filter_var(env('LOG_CLIENT_SCHEDULE', true), FILTER_VALIDATE_BOOL),
];
