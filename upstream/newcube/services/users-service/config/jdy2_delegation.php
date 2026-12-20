<?php

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托身份的参数。全部经 config() 读，config:cache 之后照样生效。
 * .env 键：PARTNER_SERVICE_URL、PARTNER_INTERNAL_TOKEN（apply-overlay.sh 从 jdy2.conf 写入）。
 * 内部接口的口令沿用 services.internal.token（INTERNAL_SERVICE_TOKEN），但委托接口**无条件**验口令，
 * 不跟 INTERNAL_TOKEN_ENFORCE 走：签发委托授权等于把客户数据交给外部人员，口令没配置时宁可整组关掉。
 */
return [
    // 委托 token 绝对有效期（小时）、空闲超时（分钟）—— 契约 P5 §7：8 小时 / 30 分钟
    'max_hours' => max(1, (int) env('DELEGATE_TOKEN_MAX_HOURS', 8)),
    'idle_minutes' => max(1, (int) env('DELEGATE_TOKEN_IDLE_MINUTES', 30)),
    // 一次性换取码最长有效期（秒）
    'code_max_ttl_seconds' => 120,

    // 换取 / 退出后向 partner-service 报会话（失败不挡进出；W3 起报不上的进重试队列，见 DelegateSessionReporter）
    'partner_url' => rtrim(trim((string) env('PARTNER_SERVICE_URL', '')), '/'),
    'partner_internal_token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),
    // W3：会话上报失败进重试队列，最多保留几天（之后删除并记 error）
    'session_outbox_keep_days' => max(1, (int) env('DELEGATE_SESSION_OUTBOX_KEEP_DAYS', 7)),
];
