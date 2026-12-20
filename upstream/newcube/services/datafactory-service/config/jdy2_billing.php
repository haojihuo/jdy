<?php

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：本服务调 billing-service 的配置（契约 product/10 §1、§2）。
 * 五个上游服务（company / forms / oss / datafactory / users）各一份，只有 service_name 的缺省值不同。
 *
 * BILLING_INTERNAL_TOKEN 为空 = 没配置：所有检查回落到上游原有逻辑，行为与改造前一致。
 * .env 由 server/apply-overlay.sh 写（D 包），值来自 jdy2.conf 的 JDY2_BILLING_INTERNAL_TOKEN、JDY2_BILLING_PORT。
 */
return [
    'enabled' => filter_var(env('BILLING_ENABLED', true), FILTER_VALIDATE_BOOL),
    'url' => (string) env('BILLING_URL', 'http://127.0.0.1:9225'),
    'token' => (string) env('BILLING_INTERNAL_TOKEN', ''),
    'service_name' => (string) env('BILLING_SERVICE_NAME', 'datafactory-service'),
    // 秒。拦截点有的在成员表加了行锁的事务里，超时宁短勿长；超时即按不可用回落
    'timeout' => (float) env('BILLING_TIMEOUT', 2),
    'connect_timeout' => (float) env('BILLING_CONNECT_TIMEOUT', 1),
    // 权益快照缓存秒数（契约：60）
    'cache_ttl' => (int) env('BILLING_CACHE_TTL', 60),
    // 连不上之后多少秒内不再尝试（熔断）
    'down_seconds' => (int) env('BILLING_DOWN_SECONDS', 10),
];
