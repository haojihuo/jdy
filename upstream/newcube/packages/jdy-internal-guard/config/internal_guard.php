<?php

/*
 * 「请求必须来自网关或合法内部服务」这层检查的配置。值由部署脚本写进各服务的 .env，读取一律走 config()，开了配置缓存也有效。
 *
 * mode（INTERNAL_GUARD_MODE）：
 *   off      不检查、不记录
 *   log      （默认）口令缺失 / 不对 / 本服务没配口令 → 记一条告警，请求照常处理
 *   enforce  以上三种情况一律 403 INTERNAL_TOKEN_REQUIRED。**本服务自己的口令没配或是空的，也是拒绝，不会放行**
 *   写了别的值按 log 处理（部署脚本写之前会校验，写错直接停）。
 */
return [
    'mode' => strtolower(trim((string) env('INTERNAL_GUARD_MODE', 'log'))),
    // 服务名默认取应用目录名（ai-service、oss-service …）；目录名和服务名不一致的机器在这里改
    'service' => trim((string) env('INTERNAL_GUARD_SERVICE', '')),
    // 同一个接口、同一种原因，多少秒内只记一条
    'log_interval' => max(1, (int) env('INTERNAL_GUARD_LOG_INTERVAL', 60)),
    // 整个服务在这段时间里最多记多少条
    'log_max' => max(1, (int) env('INTERNAL_GUARD_LOG_MAX', 60)),
    // 这两把口令原来的代码是直接读 env 的，没有配置键；这里读进来，开了配置缓存也能用
    'env' => [
        'ai_market' => trim((string) env('AI_MARKET_TOKEN', '')),
        'docgen_market' => trim((string) env('DOCGEN_MARKET_TOKEN', '')),
    ],
];
