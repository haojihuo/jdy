<?php

/**
 * jdy2 overlay 新增文件（审计修复 B 包）：身份服务的加固开关。
 *
 * 为什么单独一个文件：上游的 config/*.php 不动；这里的键全部用 config('jdy2.xxx') 读，
 * 以后就算有人执行了 config:cache，也不会像直接写 env() 那样全部取空。
 * 各键对应的 .env 键名见 audit/fix-handoff/B.md，值由 apply-overlay.sh 从 jdy2.conf 写入。
 */
return [
    // 服务间口令（Z-036）。口令本身沿用上游已有的 services.internal.token（.env：INTERNAL_SERVICE_TOKEN）。
    // 开关默认关：缺口令 / 口令错只记一条告警，请求照常处理；全部调用方都带上口令后再由人打开。
    'internal_token_enforce' => filter_var(env('INTERNAL_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),

    // 网关的本机地址（如 http://127.0.0.1:8081）。吊销 token 后用它通知网关清鉴权缓存；为空 = 不通知，等网关缓存自己过期。
    'gateway_url' => trim((string) env('GATEWAY_INTERNAL_URL', '')),

    // 身份桥内部接口的口令（Z-078：原来在控制器里直接 env()）
    'bridge_internal_token' => trim((string) env('BRIDGE_INTERNAL_TOKEN', '')),
    // 身份桥代建企业时允许指定的套餐 id（逗号分隔）。为空 = 不允许指定套餐，只能用默认套餐。
    'bridge_allowed_plan_ids' => array_values(array_filter(array_map(
        static fn (string $v): int => (int) trim($v),
        explode(',', (string) env('BRIDGE_ALLOWED_PLAN_IDS', ''))
    ), static fn (int $v): bool => $v > 0)),

    // 每次鉴权都复查账号状态和成员状态（Z-016）。出问题时可临时关掉回到上游行为。
    'member_recheck' => filter_var(env('AUTH_MEMBER_RECHECK', true), FILTER_VALIDATE_BOOL),

    // 企业管理员改成员手机号的限制（只允许改本企业代开且本人未登录过的账号）。出问题时可临时关掉回到上游行为。
    'member_mobile_guard' => filter_var(env('MEMBER_MOBILE_GUARD', true), FILTER_VALIDATE_BOOL),

    // token 空闲超时（分钟，Z-077）。0 = 不启用。有效期本身沿用上游的 SANCTUM_EXPIRATION_MINUTES。
    'token_idle_minutes' => max(0, (int) env('TOKEN_IDLE_MINUTES', 0)),
    // 建企前会话（company_id 为空的 token）单独的有效期（分钟）。0 = 跟普通 token 一样。
    'prelogin_token_ttl_minutes' => max(0, (int) env('PRELOGIN_TOKEN_TTL_MINUTES', 30)),
    // last_used_at 多久之内不重复写（秒，Z-191）。0 = 每次都写（上游行为）。
    'token_touch_seconds' => max(0, (int) env('TOKEN_TOUCH_SECONDS', 300)),

    // /auth/me 里向 company-service 取的企业摘要、成员档案缓存多久（秒，Z-067）。0 = 不缓存。
    'me_context_cache_seconds' => max(0, (int) env('ME_CONTEXT_CACHE_SECONDS', 30)),

    // 账号维度的登录失败锁定（Z-033）：窗口内连续失败这么多次后，锁到窗口结束。0 = 不启用。
    'login_max_failures' => max(0, (int) env('AUTH_LOGIN_MAX_FAILURES', 10)),
    'login_lock_minutes' => max(1, (int) env('AUTH_LOGIN_LOCK_MINUTES', 15)),
];
