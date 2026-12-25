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

    // XC：内部写接口的口令校验，不跟 INTERNAL_TOKEN_ENFORCE 走。enforce（缺省）| log | off，log / off 只用于应急。
    'internal_write_guard' => strtolower(trim((string) env('INTERNAL_WRITE_GUARD', 'enforce'))),

    // 开关一（缺省关）：同级之间不能互相改手机号、冻结、移除、解绑、改角色；超级管理员之间由企业创建人管。关 = 只管「不能动级别比自己高的人」。
    'peer_account_guard' => filter_var(env('PEER_ACCOUNT_GUARD', false), FILTER_VALIDATE_BOOL),

    // 开关二（缺省关）：代开后还没登录过的管理员，手机号和微信代绑只能由超级管理员改。company-service、users-service 两边要一起开。
    'admin_first_login_guard' => filter_var(env('ADMIN_FIRST_LOGIN_GUARD', false), FILTER_VALIDATE_BOOL),

    // 开关三（缺省关）：公众号自动登录只认本人在这个微信里输过密码的绑定，自动登录的会话只能办日常业务。两边要一起开。
    // 打开后，没输过的人下次从公众号进来要输一次密码。关着时也会记下谁输过，打开那天这些人不用再输。
    'oa_login_confirm' => filter_var(env('OA_LOGIN_CONFIRM', false), FILTER_VALIDATE_BOOL),

    // XC：短信找回密码、短信注册时，新密码不许太简单（PasswordPolicy）。平台方还没同意启用，缺省关。
    // 修改密码那一处不看这里：代码里有检查，发布时由 product/release/R16/规则.py 摘掉；要启用就两处一起开。
    'weak_password_guard' => filter_var(env('WEAK_PASSWORD_GUARD', false), FILTER_VALIDATE_BOOL),

    // XC：上游老的短信注册、短信找回密码（/auth/register、/auth/reset-password）。页面都已换成 /auth/sms/*，缺省关。
    'legacy_sms_flows' => filter_var(env('LEGACY_SMS_FLOWS', false), FILTER_VALIDATE_BOOL),

    // 网关的本机地址（如 http://127.0.0.1:8081）。吊销 token 后用它通知网关清鉴权缓存；为空 = 不通知，等网关缓存自己过期。
    'gateway_url' => trim((string) env('GATEWAY_INTERNAL_URL', '')),

    // XG：多台网关各用各的缓存时，把每台网关的内网地址都写上（逗号分隔），吊销登录时逐台通知。
    // 正式站几台网关共用 Redis，通知一台就够，不用配。为空 = 只用上面那一个。
    'gateway_urls' => array_values(array_filter(array_map('trim', explode(',', (string) env('GATEWAY_INTERNAL_URLS', ''))), static fn (string $v): bool => $v !== '')),

    // XG：代开账号超过这么多天没登录过，就不能再用初始密码登录（StaleInitialPassword）。会改变使用方式，缺省关。
    'stale_initial_password_lock' => filter_var(env('STALE_INITIAL_PASSWORD_LOCK', false), FILTER_VALIDATE_BOOL),
    'stale_initial_password_days' => max(1, (int) env('STALE_INITIAL_PASSWORD_DAYS', 7)),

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

    // 输错密码的限制（Z-033、XG，LoginGuard）：同一个账号在同一台设备 / 同一个 IP 上，窗口内错这么多次后锁到窗口结束。0 = 整个不启用。
    'login_max_failures' => max(0, (int) env('AUTH_LOGIN_MAX_FAILURES', 10)),
    'login_lock_minutes' => max(1, (int) env('AUTH_LOGIN_LOCK_MINUTES', 15)),
    // 同一个账号所有陌生来源合计：[窗口秒数, 最多错几次]。满了只挡没见过的设备和网络。0 = 不限
    'login_account_limits' => [
        [3600, max(0, (int) env('AUTH_LOGIN_ACCOUNT_PER_HOUR', 100))],
        [86400, max(0, (int) env('AUTH_LOGIN_ACCOUNT_PER_DAY', 300))],
    ],
    // 平台企业的成员（JDY2_SMS_LOGIN_EXCLUDE_COMPANIES 那几家）更严：一个陌生来源错这么多次、或所有陌生来源合计到第二个数，
    // 就锁到窗口结束（login_lock_minutes），到点自动解除。第一个写 0 = 不加严，按普通账号算；第二个写 0 = 不限合计
    'login_strict_max_failures' => max(0, (int) env('AUTH_LOGIN_PLATFORM_MAX_FAILURES', 5)),
    'login_strict_account_max' => max(0, (int) env('AUTH_LOGIN_PLATFORM_PER_WINDOW', 20)),
];
