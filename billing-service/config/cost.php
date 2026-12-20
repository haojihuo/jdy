<?php

/**
 * 成本核算器（product/billing-handoff/CC-成本核算器.md）。单价、价目、分摊规则都在页面上改（存 cost_* 表），这里只放连接和开关。
 */
return [
    // 只有平台企业的「超级管理员」能看（网关只给平台企业管理员转发 /billing/admin/*，这里再收紧到超管）
    'require_super_admin' => filter_var(env('COST_REQUIRE_SUPER_ADMIN', true), FILTER_VALIDATE_BOOLEAN),

    // AI 模型账本（ai-service 的 ai_usage_ledger，另有 ai_gen_blueprints 用来数表单张数）：只读。
    // 默认借 billing 自己的 MySQL 账号连 jdy2_newcube_ai（部署时给这个账号单独授两张表的 SELECT）。
    // 填一个 config/database.php 里已有的连接名可以改用它（测试里填默认连接）。
    'ai_connection' => env('COST_AI_CONNECTION', 'cost_ai'),
    'ai_database' => env('COST_AI_DATABASE', 'jdy2_newcube_ai'),

    // 统一点数的扣点流水（point_events）和价目表（point_prices）在同一个库，表在就自动用，不用配置（见 Sources/PointsLedgerSource、PriceCatalog）。

    // 埋点上报口（/internal/billing/cost-events）专用口令：每个服务一把，格式 "users-service:口令,site-service:口令"（口令至少 24 位）。
    // 服务身份按口令定；没配时上报口一律 403。
    'event_tokens' => (string) env('COST_EVENT_TOKENS', ''),

    // 每次同步最多搬多少条（每个来源）
    'sync_batch' => (int) env('COST_SYNC_BATCH', 5000),
];
