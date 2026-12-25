<?php

/**
 * jdy2 overlay 新增文件（审计修复 B 包）：company-service 的加固开关。
 * 全部用 config('jdy2.xxx') 读，不在代码里直接 env()（config:cache 之后 env() 取不到值）。
 * 各键对应的 .env 键名见 audit/fix-handoff/B.md。
 */
return [
    // 服务间口令（Z-036 / Z-142）。口令沿用上游已有的 services.internal.token（.env：INTERNAL_SERVICE_TOKEN）。
    // 开关默认关：缺口令 / 口令错只记告警，请求照常处理。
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

    // 单据生成内部接口的口令（原来在 DocgenCompanyServiceProvider 里直接 env()，config:cache 之后会变成空 → 入口全部 403）
    'docgen_internal_token' => trim((string) env('DOCGEN_INTERNAL_TOKEN', '')),

    // 身份桥内部接口的口令（原来在控制器里直接 env()）
    'bridge_internal_token' => trim((string) env('BRIDGE_INTERNAL_TOKEN', '')),

    // XB2（RB2 P1-2）：沙箱撤销口（DELETE internal/jdy2/form-publish）只认 installer 专用口令；为空 = 撤销口关闭
    'installer_undo_token' => trim((string) env('INSTALLER_UNDO_TOKEN', '')),

    // 企业内提权 / 代绑 / 管理员权限配置的调用者检查（Z-015 / Z-032 / Z-142）。出问题时可临时关掉回到上游行为。
    'org_guard' => filter_var(env('ORG_GUARD_ENABLED', true), FILTER_VALIDATE_BOOL),

    // 企业改名 / 注销（PUT、DELETE /companies/{id}）的服务侧调用者检查（收尾，R1-01 第二层）：
    // enforce = 不满足就 403；log = 只记日志；off = 不检查。与 INTERNAL_TOKEN_ENFORCE 无关，缺省 enforce。
    'company_write_guard' => strtolower(trim((string) env('COMPANY_WRITE_GUARD', 'enforce'))),

    // 成员列表 / 详情是否补 mobile_editable、can_delegate_bind 两个字段（收尾）。多一次到 users-service 的调用，可关。
    'member_flags' => filter_var(env('ORG_MEMBER_FLAGS', true), FILTER_VALIDATE_BOOL),

    // 租户库「已迁移」标记保留多久（秒，Z-126）。0 = 每个请求都跑一次 migrate（上游行为）。
    'tenant_schema_marker_seconds' => max(0, (int) env('TENANT_SCHEMA_MARKER_SECONDS', 3600)),

    // 套餐配置（来自 rules-service）缓存多久（秒，Z-118）。0 = 不缓存。
    'plan_cache_seconds' => max(0, (int) env('PLAN_CACHE_SECONDS', 60)),

    // 开通锁至少保持这么久（秒，Z-121）。上游默认 60 秒，建库 + 33 个迁移跑得慢时锁先过期，重试请求会并发进同一个建库流程。
    'provision_lock_min_seconds' => max(60, (int) env('PROVISION_LOCK_MIN_SECONDS', 300)),
];
