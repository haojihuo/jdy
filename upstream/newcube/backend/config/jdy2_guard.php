<?php

/*
| 网关守卫配置（overlay 新增文件，审计修复 2026-12，A 包）。
|
| 全部从网关 .env 读，由 apply-overlay.sh 从 jdy2.conf 写入；这里只放键名和默认值，不放任何口令。
| 约定：
|   - 三态开关 enforce | log | off：enforce 拦截；log 只写 warning 日志照常放行（灰度用）；off 完全不介入。
|   - 口令类为空时的行为写在各自的注释里（「先带后验」：带的一方为空就不带，验的一方看强制开关）。
*/

$mode = static function (string $key, string $default): string {
    $v = strtolower(trim((string) env($key, $default)));

    return in_array($v, ['enforce', 'log', 'off'], true) ? $v : $default;
};
$list = static function (string $key, string $default): array {
    return array_values(array_filter(array_map('trim', explode(',', (string) env($key, $default))), static fn ($s) => $s !== ''));
};
$int = static function (string $key, int $default, int $min = 0): int {
    $v = env($key);

    return is_numeric($v) ? max($min, (int) $v) : $default;
};

return [

    // ---------- 口令（修复计划 2.1） ----------
    // 网关 → 自研服务（ai / weboffice / survey）：请求头 X-Gateway-Internal-Token。为空则不带。
    'gateway_internal_token' => trim((string) env('GATEWAY_INTERNAL_TOKEN', '')),
    // 网关 → 上游原子服务（users / company / rules / forms / workflow / oss / datafactory / print）：X-Internal-Service-Token。为空则不带。
    'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    // 网关自己「验」内部口令的地方（/internal/platform-menu-templates）是否强制：
    // false 时没带口令的请求只要来自本机回环就放行（company-service 就是这么调的），公网来源一律 404。
    'internal_token_enforce' => filter_var(env('INTERNAL_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),

    // 网关 → docgen-service 的入站口令（请求头 X-Docgen-Gateway-Token）。E 包把 docgen 的入站、出站口令拆开了：
    // 新键 DOCGEN_GATEWAY_TOKEN；没配时回退到原来共用的 DOCGEN_INTERNAL_TOKEN，docgen 侧在非严格模式下两个都认。
    // 放在配置文件里读（而不是 Provider 里 env()），config:cache 之后也取得到。
    'docgen_gateway_token' => trim((string) env('DOCGEN_GATEWAY_TOKEN', '')) !== ''
        ? trim((string) env('DOCGEN_GATEWAY_TOKEN', ''))
        : trim((string) env('DOCGEN_INTERNAL_TOKEN', '')),

    // /auth/me 的 identity 字段里算「企业管理员」的取值（users-service AuthConstants 的两个标签）。
    // 网关转发 weboffice 时据此带 X-User-Is-Admin；上游改了标签文案就在这里跟着改。
    'admin_identity_labels' => $list('JDY2_GW_ADMIN_IDENTITY_LABELS', '企业超级管理员,管理员'),

    // 可信反代（Z-053）。bootstrap/app.php 的锚点补丁在启动阶段用 env() 设了一次（那时还没有 config）；
    // config:cache 之后启动阶段读不到 .env，只会得到缺省的本机地址，所以 Jdy2GatewayGuardServiceProvider 在 boot 时
    // 再按这里的值设一遍，以这里为准。
    'trusted_proxies' => $list('JDY2_GW_TRUSTED_PROXIES', '127.0.0.1,::1'),

    // ---------- 请求卫生（第二轮 R1-02、R1-03） ----------
    // 方法覆盖（X-HTTP-Method-Override 头、_method 参数）：网关按覆盖后的方法判权限，转发时头不带、_method 却留在体里，
    // 下游再按 _method 认一次，两边对「这是什么方法」看法不一致。前端和各服务都不用这个机制，一律 400。
    'method_override' => $mode('JDY2_GW_METHOD_OVERRIDE_GUARD', 'enforce'),
    // 路径解码后含 ?、#、控制字符：拼到下游 URL 上会把后半截变成查询串，按路径做的拦截全部对不上。一律 400。
    'path_hygiene' => $mode('JDY2_GW_PATH_HYGIENE', 'enforce'),

    // ---------- 平台 / 归属守卫（Z-010 ~ Z-014、Z-075、Z-076、Z-079、Z-140、Z-143） ----------
    'platform_guard' => $mode('JDY2_GW_PLATFORM_GUARD', 'enforce'),
    // 遗留 / 演示接口（role、orders、demo、orchestrate、metadata、forms/schemas、flows/definitions、flows/instances）：
    // deny = 一律 404；allow = 保持上游行为
    'legacy_routes' => strtolower(trim((string) env('JDY2_GW_LEGACY_ROUTES', 'deny'))) === 'allow' ? 'allow' : 'deny',
    // /users、/users/{id}（/users/menu 不在此列）：
    //   deny（默认）= 对所有人 404。前端、各自研服务、技能包都不经网关调这组接口；而它能改任意账号的密码和手机号，
    //                 且 users-service 这条改密路径不吊销旧 token（Z-034），所以默认整组关掉。
    //   platform    = 只有平台企业的超级管理员能用（确有运维需要时再打开；改密后旧 token 仍然有效，要知情）。
    'users_api' => strtolower(trim((string) env('JDY2_GW_USERS_API', 'deny'))) === 'platform' ? 'platform' : 'deny',
    // 企业被暂停后控制面接口也拒绝（上游只在租户业务组挂了 ensure.company.active）
    'suspended_guard' => $mode('JDY2_GW_SUSPENDED_GUARD', 'enforce'),
    // 暂停企业仍可访问的路径前缀（相对 api/v1/）：看状态、改密、退出
    'suspended_allow' => $list('JDY2_GW_SUSPENDED_ALLOW', 'auth/,companies/me/subscription,plan-center/,users/menu'),
    // 通配透传入口里拒绝 internal 段、%、.. 的前缀（相对 api/v1/）。data-factory / print 由 D 包自己的守卫管。
    'wildcard_prefixes' => $list('JDY2_GW_WILDCARD_PREFIXES', 'org,weixin,admin-perm,member-menu-grants,ai-generator'),

    // ---------- 强制改密（Z-035） ----------
    'must_change_password' => $mode('JDY2_GW_MUST_CHANGE_PASSWORD', 'enforce'),
    // must_change_password=true 的账号仍可访问的路径前缀（相对 api/v1/）。
    // users/menu、companies/me/subscription 是前端进系统必拉的两个只读接口，不放行的话页面起不来、改密弹窗出不来。
    'must_change_password_allow' => $list('JDY2_GW_MUST_CHANGE_PASSWORD_ALLOW', 'auth/,users/menu,companies/me/subscription'),

    // ---------- 公开认证入口（Z-001、Z-013、Z-033） ----------
    // 注册模式（PR2 包，契约 19 D7）：closed | invite_only | open，默认 closed，不认识的值按 closed。
    // 只管新注册入口 /auth/sms/register、/auth/sms/code(scene=register)；上游老入口 /auth/register、/auth/sms/send(scene=register) 常关。
    // invite_only = 只放行带有效推广票据的注册（partner-service ticket-check）。users-service 读同名键作为第二道开关。
    'register_mode' => (static function (): string {
        $v = strtolower(trim((string) env('JDY2_REGISTER_MODE', 'closed')));

        return in_array($v, ['invite_only', 'open'], true) ? $v : 'closed';
    })(),
    // off 时 /auth/reset-password 以及 scene=reset_password 的 /auth/sms/send 直接 403。
    // PR2 起只管找回密码：注册不再受它影响（由上面的 register_mode 决定），打开它不会放开注册。
    // 默认 off（XS / RS P1-2）：上游的找回密码会回「手机号未注册」（可枚举）、不吊销旧 token；只认显式写 on / true / 1 / yes。
    // 短信登录 / 短信找回密码走 users-service 的 /auth/sms/code 等新接口，不受这个开关影响。
    'public_sms_flows' => in_array(strtolower(trim((string) env('AUTH_PUBLIC_SMS_FLOWS', 'off'))), ['on', 'true', '1', 'yes'], true),
    // 公开建企业入口丢弃请求体里的 plan_id（一律走默认试用套餐）
    'strip_public_plan_id' => filter_var(env('JDY2_GW_STRIP_PUBLIC_PLAN_ID', true), FILTER_VALIDATE_BOOL),
    'throttle' => $mode('JDY2_GW_THROTTLE', 'enforce'),
    // 阈值故意留得宽：同一出口 IP 的大企业早高峰集中登录不能被误伤，按账号和来源的失败计数（users-service 的 LoginGuard）才是防撞库的主力。
    'throttle_limits' => [
        'login_ip_per_min' => $int('JDY2_GW_THROTTLE_LOGIN_IP_PER_MIN', 120, 1),
        // 按账号数输错次数在 users-service（LoginGuard），那里知道账号和来源
        // 公众号首次进入（oa-bindlogin）：同一 IP 10 分钟内最多输错几次密码
        'oa_bind_ip_fails' => $int('JDY2_GW_THROTTLE_OA_BIND_IP_FAILS', 30, 1),
        'sms_ip_per_hour' => $int('JDY2_GW_THROTTLE_SMS_IP_PER_HOUR', 30, 1),
        'sms_mobile_per_hour' => $int('JDY2_GW_THROTTLE_SMS_MOBILE_PER_HOUR', 5, 1),
        'sms_mobile_per_day' => $int('JDY2_GW_THROTTLE_SMS_MOBILE_PER_DAY', 10, 1),
        'register_ip_per_hour' => $int('JDY2_GW_THROTTLE_REGISTER_IP_PER_HOUR', 20, 1),
        'reset_ip_per_hour' => $int('JDY2_GW_THROTTLE_RESET_IP_PER_HOUR', 20, 1),
        'reset_mobile_per_hour' => $int('JDY2_GW_THROTTLE_RESET_MOBILE_PER_HOUR', 5, 1),
        'create_enterprise_user_per_day' => $int('JDY2_GW_THROTTLE_CREATE_ENT_USER_PER_DAY', 5, 1),
        'create_enterprise_ip_per_day' => $int('JDY2_GW_THROTTLE_CREATE_ENT_IP_PER_DAY', 30, 1),
    ],

    // ---------- 同一来源撞很多账号（XG，LoginSpray）。初始密码固定不变，靠这里防批量撞 ----------
    // 数的是不同账号的个数：[窗口秒数, 单个 IP 上限, 同一网段上限]。超了只挡这个网段没登录成功过的账号，并提示用短信登录。0 = 不限。
    // 给得宽：一家公司几百人共用一个出口，开通当天集中首次登录也要过得去；人更多就调大 JDY2_GW_SPRAY_INITIAL_IP_PER_HOUR。
    'spray_limits' => [
        'initial' => [
            [3600, $int('JDY2_GW_SPRAY_INITIAL_IP_PER_HOUR', 150), $int('JDY2_GW_SPRAY_INITIAL_NET_PER_HOUR', 300)],
            [86400, $int('JDY2_GW_SPRAY_INITIAL_IP_PER_DAY', 500), $int('JDY2_GW_SPRAY_INITIAL_NET_PER_DAY', 1000)],
        ],
        'failed' => [
            [3600, $int('JDY2_GW_SPRAY_FAILED_IP_PER_HOUR', 60), $int('JDY2_GW_SPRAY_FAILED_NET_PER_HOUR', 150)],
            [86400, $int('JDY2_GW_SPRAY_FAILED_IP_PER_DAY', 300), $int('JDY2_GW_SPRAY_FAILED_NET_PER_DAY', 600)],
        ],
        'all' => [
            [600, $int('JDY2_GW_SPRAY_ALL_IP_PER_10MIN', 400), $int('JDY2_GW_SPRAY_ALL_NET_PER_10MIN', 800)],
        ],
    ],
    // 全平台一小时内有这么多不同账号在试，就记一条紧急日志（每类每小时最多一条），不拦人。0 = 不告警
    'spray_alert_per_hour' => ['initial' => $int('JDY2_GW_SPRAY_ALERT_INITIAL', 500), 'failed' => $int('JDY2_GW_SPRAY_ALERT_FAILED', 500)],
    'initial_password' => (string) env('DEFAULT_PROVISION_PASSWORD', '123456'),

    // ---------- 鉴权缓存（Z-034、Z-067、Z-128） ----------
    // /auth/me 结果放共享缓存（默认缓存仓库，线上是 file）。TTL 就是「吊销最迟多久生效」，所以给得短；0 = 不缓存。
    'me_cache_ttl' => $int('JDY2_GW_ME_CACHE_TTL', 15),
    // 无效 token 的负缓存秒数（挡住拿坏 token 连打把 users 池打满）；0 = 不缓存
    'me_negative_ttl' => $int('JDY2_GW_ME_NEGATIVE_TTL', 10),
    // 网关 → users /auth/me 的超时秒数
    'me_timeout' => $int('JDY2_GW_ME_TIMEOUT', 10, 1),

    // ---------- 超时（Z-121、Z-122） ----------
    // 建企业：网关 → users。要大于 users → company 的开通超时（COMPANY_SERVICE_PROVISION_TIMEOUT，线上 60）
    'create_enterprise_timeout' => $int('JDY2_GW_CREATE_ENTERPRISE_TIMEOUT', 90, 5),
    // AI 透传：普通请求 / 明确的慢接口
    'ai_default_timeout' => $int('JDY2_GW_AI_DEFAULT_TIMEOUT', 60, 5),
    'ai_slow_timeout' => $int('JDY2_GW_AI_SLOW_TIMEOUT', 300, 5),

    // ---------- SSE（Z-047） ----------
    // 同一用户同时最多几条 AI 流（经网关）；0 = 不限
    'ai_sse_max_per_user' => $int('JDY2_GW_AI_SSE_MAX_PER_USER', 4),
    // 单条流在网关最多保持多少秒，到点由网关收尾，前端按游标重连；默认与原来一致（26 分钟），等前端重连逻辑上线后再调小
    'ai_sse_max_seconds' => $int('JDY2_GW_AI_SSE_MAX_SECONDS', 1560, 30),

    // ---------- 套餐（Z-097、Z-144） ----------
    // 身份桥查不到时，对「之前确认过已绑定」的企业是否按锁定处理；以及连续查不到多久之后才锁（给桥重启留余量）
    'bridge_lock_fail_closed' => filter_var(env('BRIDGE_PLAN_LOCK_FAIL_CLOSED', true), FILTER_VALIDATE_BOOL),
    'bridge_lock_fail_grace_minutes' => $int('BRIDGE_PLAN_LOCK_FAIL_GRACE_MINUTES', 30),
    // 非平台企业读 /plans 时过滤掉未上架 / 未确认 / 内部套餐
    'plan_read_filter' => filter_var(env('JDY2_GW_PLAN_READ_FILTER', true), FILTER_VALIDATE_BOOL),

    // 平台企业的成员是否也下发「套餐中心」菜单（第二轮 R3-08）。缺省 false：平台企业不需要套餐，侧栏不显示这一项。
    // 前端已经对平台企业隐藏了首页套餐卡片和 AI 额度角标的入口，plan-center 页面也不再要求菜单准入，所以不下发不会 403。
    // 设成 true 会让平台企业成员的侧栏多出「套餐中心」（页面里写着「平台企业，无需套餐」）。
    'plan_center_for_platform' => filter_var(env('PLAN_CENTER_MENU_FOR_PLATFORM', false), FILTER_VALIDATE_BOOL),

    // ---------- 菜单（Z-180、Z-104） ----------
    // /users/menu 不下发的 routeKey（4 个「敬请期待」占位页）
    // 给「不进侧栏」的 overlay 页面补下发 routeKey，前端才能给它们加菜单准入（requiresServerMenu）。
    // 这些页面在前端都是 hideInMenu，下发了也不会出现在侧栏里。false = 不补（前端若已加准入，这些页面会 403）。
    'menu_grant' => filter_var(env('JDY2_GW_MENU_GRANT', true), FILTER_VALIDATE_BOOL),
    // 所有已进入企业的成员都下发
    'menu_grant_all' => $list('JDY2_GW_MENU_GRANT_ALL', 'ai-insight,weboffice'),
    // 有 AI 建系统权限的人才下发（问 ai-service 的 acl/me；问不到时退回「能进 CUBE 系统设置的人」）
    // ai-settings / ai-settings_rules：企业「AI 生成规则」页（AI 生成增强 A7），入口在 AI 系统设置页
    'menu_grant_ai' => $list('JDY2_GW_MENU_GRANT_AI', 'ai-system,ai-studio,ai-settings,ai-settings_rules'),
    // 平台企业的超级管理员在「平台管理」下多的 AI 页面（AI 生成增强 A1 / A7）；置空 = 不下发
    'menu_platform_ai' => $list('JDY2_GW_MENU_PLATFORM_AI', 'platform-manage_ai-models,platform-manage_ai-rules,platform-manage_sys-ai-prompts,platform-manage_sys-ai-patterns,platform-manage_sys-ai-experts,platform-manage_sys-ai-quota,platform-manage_sys-ai-tools,platform-manage_guide-chat,platform-manage_sys-guide,platform-manage_biz-flow,platform-manage_cost-accounting'),
    // platform-manage_package-config：上游「套餐配置」已被 billing「版本套餐」取代（平台后台 M1），隐藏避免两套套餐并存
    'menu_hidden_route_keys' => $list(
        'JDY2_GW_MENU_HIDDEN_ROUTE_KEYS',
        'org-permission_external-org,org-permission_external-permission,user-center_admin-backend,platform-manage_product-listing,platform-manage_package-config'
    ),
];
