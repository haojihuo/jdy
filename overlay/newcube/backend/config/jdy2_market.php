<?php

/**
 * 应用市场接入网关的配置（overlay 新增文件，市场 MG 包；契约 product/15 §1、§2、§6.1）。
 * 全部来自 .env（config:cache 安全），由部署脚本（MD 包：apply-overlay.sh 的市场段）从 jdy2.conf 写入：
 *
 *   ATOMIC_MARKET_URL           = http://127.0.0.1:<JDY2_MARKET_PORT，默认 9226>
 *   MARKET_GATEWAY_TOKEN        = JDY2_MARKET_GATEWAY_TOKEN   网关 → market 转发浏览器请求（X-Market-Gateway-Token）；空 → 转发 503
 *   MARKET_INTERNAL_TOKEN       = JDY2_MARKET_INTERNAL_TOKEN  网关 → market 内部口（menu-context、runtime-snapshot），
 *                                                             以及 market → 网关的 cache-bust / platform-info（X-Market-Internal-Token）；
 *                                                             空 → 不注入市场菜单、闸门放行、cache-bust 一律 404
 *   MARKET_LICENSE_ENFORCE      = off | shadow | on           运行时授权闸门（默认 off；shadow 只记日志不拦；on 才拦）
 *   MARKET_MENU_INJECT          = true                        关掉只是不注入菜单，转发照常
 *   MARKET_PLATFORM_VERSION / MARKET_SCHEMA_VERSION           platform-info 回给 installer 做包兼容检查
 *
 * 不写任何口令值；缺省全空。
 */
return [
    'url' => rtrim((string) env('ATOMIC_MARKET_URL', 'http://127.0.0.1:9226'), '/'),
    'gateway_token' => trim((string) env('MARKET_GATEWAY_TOKEN', '')),
    'internal_token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),

    // off：不拦不记；shadow：命中与「认不出系统」都写日志、不拦；on：拦。其他取值一律按 off（写错了不能变成误拦）
    'license_enforce' => strtolower(trim((string) env('MARKET_LICENSE_ENFORCE', 'off'))),

    'menu_inject' => filter_var(env('MARKET_MENU_INJECT', true), FILTER_VALIDATE_BOOLEAN),

    'platform_version' => (string) env('MARKET_PLATFORM_VERSION', '1.0.0'),
    'schema_version' => (string) env('MARKET_SCHEMA_VERSION', '1'),

    // 运行时快照缓存（M3 §5.2、§5.4）：新鲜 60 秒；最后一次成功的快照可用 24 小时；企业没有任何市场系统时缓存 10 分钟
    'snapshot_ttl' => (int) env('MARKET_SNAPSHOT_TTL', 60),
    'snapshot_stale_ttl' => (int) env('MARKET_SNAPSHOT_STALE_TTL', 86400),
    'snapshot_empty_ttl' => (int) env('MARKET_SNAPSHOT_EMPTY_TTL', 600),

    // 审批在办实例在只读开始后还能办理的天数（M3 §5.2「只读开始后 30 天内」）
    'readonly_act_days' => (int) env('MARKET_READONLY_ACT_DAYS', 30),
];
