<?php

/*
 * jdy2 平台后台 W1（日志中心 LG2 / LG3）：网关审计采集 Jdy2AuditTap 的配置（overlay 新增文件，自动加载为 config('jdy2_log.*')）。
 * 放配置文件而不是在 Provider 里读 env()：网关会 config:cache。
 * .env 键由 server/31-log-service.sh 写：ATOMIC_LOG_URL、LOG_INTERNAL_TOKEN、LOG_HASH_KEY、LOG_CENTER_ENABLED。
 *
 * 路由映射 route_map：「方法 + 相对 api/v1 的路径模式」→ module / action / 对象类型 / 对象 id 取哪段 / 敏感级别。
 *   模式写法：{name} = 一段路径（取值可作对象 id），* = 任意（含 /）；方法写 * 表示任意写方法。先匹配先用。
 *   没配到的写请求照样记：module = 路径第一段，action = http.<方法>，不会漏。
 */
$bool = static fn (string $key, bool $default): bool => filter_var(env($key, $default ? 'true' : 'false'), FILTER_VALIDATE_BOOL);

return [
    // D8：默认 true（采集）。false = 网关不写 spool（已有的 spool 照样投递完）
    'enabled' => $bool('LOG_CENTER_ENABLED', true),
    'url' => rtrim(trim((string) env('ATOMIC_LOG_URL', 'http://127.0.0.1:9231')), '/'),
    'internal_token' => trim((string) env('LOG_INTERNAL_TOKEN', '')),
    // 登录日志 account_hash 的 HMAC 密钥（= log-service 的 LOG_HASH_KEY）。没配时不存 account_hash（只存掩码）
    'hash_key' => trim((string) env('LOG_HASH_KEY', '')),
    'service_name' => 'gateway',

    // spool：<dir>/log-YYYYMMDDHHmm.jsonl（每分钟一个，0640），jdy2:log-flush 每分钟投递已经过去的那些分钟
    'spool_dir' => (string) env('JDY2_LOG_SPOOL_DIR', ''),
    'flush_batch' => 500,
    'http_timeout' => max(1, (int) env('JDY2_LOG_HTTP_TIMEOUT', 5)),
    // spool 积压上限：超过就从最老的文件开始丢（记一条安全事件 audit_spool_dropped）；超过天数的同样丢
    'spool_max_mb' => max(16, (int) env('JDY2_LOG_SPOOL_MAX_MB', 512)),
    'spool_max_age_days' => max(1, (int) env('JDY2_LOG_SPOOL_MAX_AGE_DAYS', 14)),
    // spool 所在盘剩余低于这么多 MB 就不再写（fail-open：请求照常，记 error 日志）
    'spool_min_free_mb' => max(0, (int) env('JDY2_LOG_SPOOL_MIN_FREE_MB', 50)),

    // 不记的路径（相对 api/v1，fnmatch 写法）：回调、内部口、匿名高频公开口、健康检查
    'skip_paths' => [
        'internal/*', 'platform/health', 'mp/notify', 'pay/notify/*', 'weixin/callback', 'weixin/domain-verify/*',
        'survey-public/*', 'data-factory/flows/*/scheduled-run', 'external-auth/context', 'auth/me', 'auth/sms/options',
        'weixin/bind/test-confirm',
    ],

    // 名义上是写（POST）、实际是查询或高频心跳的：不记（fnmatch）。auth/* 里不在 login_routes 的（发验证码等）也不记
    'read_like_writes' => [
        'forms/instances/query', 'system-apps/*/columns/*/dashboard/runtime-query*', 'rules/evaluate', 'approval-runtime/tasks/*/read',
        'ai-generator/*/stream*', 'partner/activity*',
        'oss/uploads', 'oss/uploads/*/parts/*', // 分片上传的中间步骤；「完成」那一步照记
    ],

    // 敏感读（GET 也记）：导出、看客户账号 / 详情、下载原件。fnmatch 写法
    'sensitive_reads' => [
        '*export*', 'platform/customers/*/accounts', 'platform/customers/*/info', 'platform/contracts/*',
        'billing/admin/*/export*', 'partner/admin/audit-logs*', 'admin-perm/*', 'customer-center/*',
    ],

    // 平台侧（side=platform）的路径：正则，相对 api/v1
    'platform_paths' => [
        '#^platform/#', '#^billing/admin(/|$)#', '#^partner/admin(/|$)#', '#^market/admin(/|$)#', '#^ai-generator/admin(/|$)#',
        '#^plans(/|$)#', '#^company-cert/applications/[^/]+/(approve|reject)$#', '#^customer-center(/|$)#', '#^ops/#',
    ],

    // 登录类路由（LG3）：路径 => [event, method, 只记失败?]
    'login_routes' => [
        'auth/companies' => ['verify', 'password', true],
        'auth/login' => ['login', 'password', false],
        'auth/prelogin-session' => ['login', 'password', false],
        'auth/wechat/companies' => ['verify', 'wechat_open', true],
        'auth/wechat/login' => ['login', 'wechat_open', false],
        'auth/wechat/oa-login' => ['login', 'wechat_oa', false],
        'auth/wechat/oa-bindlogin' => ['login', 'wechat_oa', false],
        'auth/sms/companies' => ['verify', 'sms', true],
        'auth/sms/login' => ['login', 'sms', false],
        'auth/delegate/exchange' => ['token_exchange', 'delegate', false],
        'auth/delegate/exit' => ['logout', 'delegate', false],
        'auth/logout' => ['logout', 'token', false],
        'auth/change-password' => ['change_password', 'password', false],
        'auth/reset-password' => ['reset_password', 'sms', false],
        'auth/sms/reset-password' => ['reset_password', 'sms', false],
        'auth/register' => ['register', 'password', false],
        'auth/sms/register' => ['register', 'sms', false],
    ],
    // 登录请求体里只看这几个键拿账号（顺序优先）；口令类字段一个都不读
    'account_keys' => ['username', 'account', 'mobile', 'phone'],

    // [方法, 模式, module, action, target_type, 对象 id 取哪个 {名字}（null = 不取）, 级别]
    'route_map' => [
        // 表单
        ['POST', 'forms/designer/definitions', 'form', 'form.design.save', 'form_definition', null, 2],
        ['POST', 'forms/instances', 'form_data', 'data.create', 'form_instance', null, 1],
        ['PATCH', 'forms/instances', 'form_data', 'data.update', 'form_instance', null, 1],
        ['DELETE', 'forms/instances', 'form_data', 'data.delete', 'form_instance', null, 2],
        ['*', 'forms/instances/subform-lines', 'form_data', 'data.subform.write', 'form_instance', null, 1],
        ['POST', 'forms/schemas', 'form', 'form.schema.save', 'form_schema', null, 2],
        // 系统 / 栏目 / 发布
        ['POST', 'system-apps', 'system', 'system.create', 'system_app', null, 2],
        ['PUT', 'system-apps/{id}/access-members', 'system', 'system.access.update', 'system_app', 'id', 2],
        ['PUT', 'system-apps/{id}', 'system', 'system.update', 'system_app', 'id', 2],
        ['POST', 'system-apps/{id}/close', 'system', 'system.close', 'system_app', 'id', 2], // jdy2-close: log
        ['POST', 'system-apps/{id}/reopen', 'system', 'system.reopen', 'system_app', 'id', 2],
        ['POST', 'system-apps/{id}/destroy', 'system', 'system.delete', 'system_app', 'id', 3],
        ['DELETE', 'system-apps/{id}', 'system', 'system.delete', 'system_app', 'id', 3],
        ['PUT', 'system-apps/{sid}/columns/{id}/publish', 'column', 'column.publish', 'column', 'id', 2],
        ['POST', 'system-apps/{sid}/columns/{id}/dashboard/definition', 'column', 'dashboard.save', 'column', 'id', 2],
        ['POST', 'system-apps/{sid}/columns/{id}/aggregate/definition', 'column', 'aggregate.save', 'column', 'id', 2],
        ['PUT', 'system-apps/{sid}/columns/{id}/name', 'column', 'column.rename', 'column', 'id', 1],
        ['PUT', 'system-apps/{sid}/columns/{id}/move', 'column', 'column.move', 'column', 'id', 1],
        ['POST', 'system-apps/{sid}/columns/{id}/restore', 'column', 'column.restore', 'column', 'id', 2],
        ['DELETE', 'system-apps/{sid}/columns/{id}', 'column', 'column.delete', 'column', 'id', 2],
        ['POST', 'system-apps/{sid}/columns', 'column', 'column.create', 'system_app', 'sid', 1],
        ['*', 'columns/{id}/*', 'column', 'column.legacy_write', 'column', 'id', 1],
        ['DELETE', 'columns/{id}', 'column', 'column.delete', 'column', 'id', 2],
        // 流程
        ['POST', 'approval-flows/{id}/enable', 'workflow', 'workflow.enable', 'approval_flow', 'id', 2],
        ['DELETE', 'approval-flows/{id}', 'workflow', 'workflow.delete', 'approval_flow', 'id', 2],
        ['POST', 'approval-flows/stuck/{id}/resolve', 'approval', 'approval.admin_resolve', 'approval_instance', 'id', 2],
        ['POST', 'approval-flows*', 'workflow', 'workflow.save', 'approval_flow', null, 2],
        ['POST', 'approval-runtime/start', 'approval', 'approval.start', 'approval_instance', null, 1],
        ['POST', 'approval-runtime/tasks/{id}/actions', 'approval', 'approval.act', 'approval_task', 'id', 1],
        ['POST', 'approval-runtime/instances/{id}/revoke', 'approval', 'approval.revoke', 'approval_instance', 'id', 1],
        // 成员 / 角色 / 权限 / 组织
        ['POST', 'users', 'member', 'user.create', 'user', null, 2],
        ['PUT', 'users/{id}', 'member', 'user.update', 'user', 'id', 2],
        ['DELETE', 'users/{id}', 'member', 'user.delete', 'user', 'id', 3],
        ['POST', 'role/batch-delete', 'role', 'role.batch_delete', 'role', null, 3],
        ['POST', 'role', 'role', 'role.create', 'role', null, 2],
        ['PUT', 'role/{id}', 'role', 'role.update', 'role', 'id', 2],
        ['DELETE', 'role/{id}', 'role', 'role.delete', 'role', 'id', 3],
        ['*', 'admin-perm/*', 'permission', 'perm.admin.write', 'admin_perm', null, 3],
        ['GET', 'admin-perm/*', 'permission', 'perm.admin.view', 'admin_perm', null, 2],
        ['*', 'member-menu-grants/*', 'permission', 'perm.grant.write', 'menu_grant', null, 2],
        ['GET', 'org/export*', 'org', 'org.export', 'org', null, 2],
        ['POST', 'org/import*', 'org', 'org.import', 'org', null, 2],
        ['*', 'org/*', 'org', 'org.write', 'org', null, 1],
        // 企业 / 套餐 / 认证（平台侧）
        ['POST', 'auth/create-enterprise', 'company', 'company.create', 'company', null, 2],
        ['*', 'companies/{id}', 'company', 'company.write', 'company', 'id', 3],
        ['POST', 'companies', 'company', 'company.create', 'company', null, 3],
        ['*', 'plans*', 'plan', 'plan.write', 'plan', null, 3],
        // 公众号绑定向导（契约 product/31）：只记谁做了哪个动作，请求体不进日志
        ['POST', 'weixin/bind/credentials', 'company', 'weixin.bind.credentials', 'company', null, 3],
        ['POST', 'weixin/bind/menu/restore', 'company', 'weixin.bind.menu_restore', 'company', null, 2],
        ['POST', 'weixin/bind/menu', 'company', 'weixin.bind.menu', 'company', null, 2],
        ['POST', 'weixin/bind/login', 'company', 'weixin.bind.login', 'company', null, 3],
        ['POST', 'weixin/bind/domain-file', 'company', 'weixin.bind.domain_file', 'company', null, 2],
        ['DELETE', 'weixin/bind', 'company', 'weixin.bind.unbind', 'company', null, 3],
        ['PUT', 'weixin/config', 'company', 'weixin.config.update', 'company', null, 3],
        ['POST', 'platform/customers/{id}/change-plan', 'customer', 'customer.change_plan', 'company', 'id', 3],
        ['POST', 'platform/customers/{id}/extend-period', 'customer', 'customer.extend_period', 'company', 'id', 3],
        ['PUT', 'platform/customers/{id}/suspend', 'customer', 'customer.suspend', 'company', 'id', 3],
        ['PUT', 'platform/customers/{id}/restore', 'customer', 'customer.restore', 'company', 'id', 3],
        ['PUT', 'platform/customers/{id}/follow-up', 'customer', 'customer.follow_up', 'company', 'id', 2],
        ['GET', 'platform/customers/{id}/accounts', 'customer', 'customer.view_accounts', 'company', 'id', 2],
        ['GET', 'platform/customers/{id}/info', 'customer', 'customer.view_info', 'company', 'id', 2],
        ['*', 'platform/customers/{cid}/contracts*', 'contract', 'contract.write', 'company', 'cid', 3],
        ['GET', 'platform/contracts/*', 'contract', 'contract.view', 'contract', null, 2],
        ['POST', 'company-cert/applications/{id}/approve', 'company_cert', 'cert.approve', 'cert_application', 'id', 3],
        ['POST', 'company-cert/applications/{id}/reject', 'company_cert', 'cert.reject', 'cert_application', 'id', 3],
        ['POST', 'company-cert/*', 'company_cert', 'cert.submit', 'cert_application', null, 1],
        // 文件 / 打印 / 数据工厂
        ['POST', 'oss/files', 'file', 'file.upload', 'file', null, 1],
        ['POST', 'oss/uploads/{id}/complete', 'file', 'file.upload', 'file', null, 1],
        ['POST', 'oss/files/{id}/purge', 'file', 'file.purge', 'file', 'id', 2],
        ['DELETE', 'oss/files/{id}', 'file', 'file.delete', 'file', 'id', 1],
        ['POST', 'user/avatar', 'member', 'user.avatar', 'user', null, 1],
        ['*', 'print-templates/*', 'print', 'print.template.write', 'print_template', null, 1],
        ['*', 'data-factory/*', 'datafactory', 'datafactory.write', 'flow', null, 1],
        // 自研服务（平台端写操作都是 L3；企业端按 L1）
        ['*', 'billing/admin/*', 'billing', 'billing.admin.write', null, null, 3],
        ['*', 'partner/admin/*', 'partner', 'partner.admin.write', null, null, 3],
        ['*', 'market/admin/*', 'market', 'market.admin.write', null, null, 3],
        ['*', 'ai-generator/admin/*', 'ai', 'ai.admin.write', null, null, 3],
    ],
];
