<?php

/*
 * 接 billing-service（套餐 · 钱包 · 计量，契约见 product/10-套餐钱包研发契约.md §5.2）。
 *   BILLING_ENABLED          总开关；false = 整个接入关掉，行为回到接入之前（运维兜底用）
 *   BILLING_URL              billing-service 地址
 *   BILLING_INTERNAL_TOKEN   服务 → billing 的内部口令（jdy2.conf 的 JDY2_BILLING_INTERNAL_TOKEN）；空 = 不接
 * 没配地址或口令时等于关闭：口令没配好就去问，billing 只会回 403，大任务全被当成「billing 不可用」拒掉。
 */
return [
    'enabled' => filter_var(env('BILLING_ENABLED', true), FILTER_VALIDATE_BOOL),
    'url' => rtrim((string) env('BILLING_URL', 'http://127.0.0.1:9225'), '/'),
    'token' => trim((string) env('BILLING_INTERNAL_TOKEN', '')),
    // X-Service-Name，也是幂等键前缀
    'service' => 'weboffice-service',
    'timeout' => (int) env('BILLING_TIMEOUT', 3),
    // 权益快照缓存（秒，契约定 60）
    'cache_ttl' => (int) env('BILLING_CACHE_TTL', 60),
    // 问不到 billing 后多久内不再去问（秒）：别让每个请求都等一次超时
    'down_ttl' => (int) env('BILLING_DOWN_TTL', 10),
    'reserve_ttl' => (int) env('BILLING_RESERVE_TTL', 1800),
    // 生成任务占着的并发槽位多久自动回收（秒）：和 RunPipelineJob 的超时一致，任务异常退出也不会永久占着
    'run_slot_ttl' => (int) env('BILLING_RUN_SLOT_TTL', 1800),
    // 不受限企业（平台 / INTERNAL）的用量也报给 billing：用量排行、成本报表要看
    'commit_exempt' => filter_var(env('BILLING_COMMIT_EXEMPT', true), FILTER_VALIDATE_BOOL),
    // 待补账补交多少次还不成就报 error 日志（不丢，继续退避重试）
    'pending_alert_attempts' => 30,
    // WPS 同时编辑槽位的 ttl（秒，最长 600）：编辑器每次回调续期，关掉后最多这么久自动回收
    'wps_slot_ttl' => (int) env('BILLING_WPS_SLOT_TTL', 600),
];
