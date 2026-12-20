<?php

/**
 * jdy2 overlay 新增文件（审计修复 2026-12，C 包）：workflow-service 这一侧的开关和口令。
 * 为什么是配置文件而不是 Provider 里 env()：见 forms-service 的同名文件。
 */
return [
    // 服务间共享口令（请求头 X-Internal-Service-Token）
    'internal_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),

    // 强制开关：false 只记日志，true 才拒绝（口令没配也拒绝）
    'internal_token_enforce' => filter_var(env('INTERNAL_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOLEAN),

    // 跨应用列表（tasks/mine、instances/mine、tasks/mine/count）一次最多带多少个 system_id（Z-130）
    'max_system_ids' => (int) env('JDY2_APPROVAL_MAX_SYSTEM_IDS', 200),

    // 启流时对同一张单加的命名锁最多等几秒（Z-087 / Z-114）
    'start_lock_wait_seconds' => (int) env('JDY2_APPROVAL_START_LOCK_WAIT', 5),
];
