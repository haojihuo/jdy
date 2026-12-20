<?php

/*
 * F 包（委托）配置，由 DelegationServiceProvider mergeConfigFrom 成 config('delegation.*')（config:cache 时一并固化）。
 * 总开关沿用 A 的 config('partner.delegation_enabled') / config('partner.sandbox_enabled')（Z11），这里不重复。
 *
 * 出站地址与口令（.env 键名，值由部署脚本写；I 包）：
 *   JDY2_USERS_URL     users-service（委托授权、一次性换取码）     头 X-Internal-Service-Token = INTERNAL_SERVICE_TOKEN
 *   JDY2_COMPANY_URL   company-service（影子成员）                头同上
 *   JDY2_FORMS_URL     forms-service（数据回滚：恢复 / 回退 / 撤销新增）头 X-Partner-Internal-Token = PARTNER_INTERNAL_TOKEN（+ 上面那个）
 */
return [
    'users_url' => rtrim((string) env('JDY2_USERS_URL', 'http://127.0.0.1:9206'), '/'),
    'company_url' => rtrim((string) env('JDY2_COMPANY_URL', 'http://127.0.0.1:9207'), '/'),
    'forms_url' => rtrim((string) env('JDY2_FORMS_URL', 'http://127.0.0.1:9202'), '/'),
    'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    'timeout' => max(1, (int) env('DELEGATION_HTTP_TIMEOUT', 8)),

    // W4：网关推送地址（W2 的 GatewayNotifier 读它）。不设 = null → 默认 http://127.0.0.1:8081；设成空串 = 关闭推送。
    // 单测环境（APP_ENV=testing）默认关闭：其他模块的测试也会走到设计锁 / 状态机，不能去连服务器上真在跑的网关
    'gateway_url' => env('JDY2_GATEWAY_URL', env('APP_ENV') === 'testing' ? '' : null),

    // 时限默认值（12 §7 拍板：接受 24 小时、首次进入 48 小时）
    'accept_hours' => 24,
    'first_enter_hours' => 48,
    'review_remind_days' => 7,
    'gray_days' => 7,
    'acceptance_days' => 14,          // 验收期，期满自动完成；回滚入口关闭
    'close_after_days' => 7,          // 完成后 7 天（或评价完成）关闭
    'access_grace_days' => 14,        // 访问有效期默认 = 交付期限 + 14 天
    'sandbox_keep_days' => 30,        // 结束后沙箱保留
    'data_rollback_after_terminate_days' => 14,
    'enter_code_ttl' => 60,           // 一次性进入码（秒）
    'rollback_ticket_ttl' => 120,     // 数据回滚票据（秒）：partner → forms → 回来兑换，同一次请求里用完（X2）
    'audit_keep_years' => 3,          // 操作日志保存期（Q9）
    // W4（F §5 第 24 条）：发布中超过这么久（分钟）、或发布任务已结束，平台才能发起「终止卡住的发布」（双人）
    'publishing_stuck_minutes' => max(10, (int) env('DELEGATION_PUBLISHING_STUCK_MINUTES', 120)),

    // AI 点数：伙伴出（默认，D3）；客户出时默认上限
    'default_ai_payer' => 'PARTNER',
    'default_customer_ai_cap' => 2000,

    // 企业侧谁能发起 / 管理委托：默认只有超管（P5 §4.1 的 perm_key partnerDelegation 由网关菜单控制，这里不认 admin，宁紧勿松）
    'customer_manage_roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('DELEGATION_CUSTOMER_ROLES', 'super_admin'))))),

    // 伙伴内可以接委托 / 指派成员的团队角色
    'partner_manage_roles' => ['PARTNER_ADMIN'],
    // 可被指派进委托的团队角色（另：伙伴超管自己）
    'assignable_roles' => ['DELEGATE_STAFF', 'PARTNER_ADMIN'],

    // 委托内角色 → 能进哪一侧
    'role_targets' => [
        'lead' => ['sandbox', 'production'],
        'builder' => ['sandbox'],
        'data_operator' => ['production'],
        'viewer' => ['sandbox'],
    ],
];
