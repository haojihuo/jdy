<?php

/*
 * 发布器（原网关 AiImport）直连的原子服务地址。
 * 迁入 ai-service 后，网关只剩透传；落库由这里的 TenantWriter 用 X-Company-Id / X-User-Id 直接写各原子服务。
 */
return [
    'mode' => env('ATOMIC_MODE', 'remote'),

    'users_url' => rtrim(env('ATOMIC_USERS_URL', 'http://127.0.0.1:9206'), '/'),
    'company_url' => rtrim(env('ATOMIC_COMPANY_URL', 'http://127.0.0.1:9207'), '/'),
    'forms_url' => rtrim(env('ATOMIC_FORMS_URL', 'http://127.0.0.1:9202'), '/'),
    'workflow_url' => rtrim(env('ATOMIC_WORKFLOW_URL', 'http://127.0.0.1:9203'), '/'),
    'print_url' => rtrim(env('ATOMIC_PRINT_URL', 'http://127.0.0.1:9212'), '/'),
    'data_factory_url' => rtrim(env('ATOMIC_DATAFACTORY_URL', 'http://127.0.0.1:9210'), '/'),
    'data_factory_app_id' => (int) env('DF_APP_ID', 1),

    /*
     * R2 单据生成规则：docgen-service 只收网关转发来的请求，要带网关的入站口令（与网关同一把 DOCGEN_GATEWAY_TOKEN，
     * 没配回退旧的共用口令 DOCGEN_INTERNAL_TOKEN）。没配时发布 / 同步跳过生成规则并照实提醒，不算失败。
     */
    'docgen_url' => rtrim((string) env('ATOMIC_DOCGEN_URL', 'http://127.0.0.1:9223'), '/'),
    'docgen_token' => trim((string) env('DOCGEN_GATEWAY_TOKEN', '')) !== '' ? trim((string) env('DOCGEN_GATEWAY_TOKEN', '')) : trim((string) env('DOCGEN_INTERNAL_TOKEN', '')),

    /*
     * 访问控制总开关。只在 phpunit 里关掉（老用例直接打 X-Company-Id 头，不走权限名单）。
     */
    'acl_enabled' => filter_var(env('AI_ACL_ENABLED', true), FILTER_VALIDATE_BOOL),

    /*
     * 网关 → 本服务的内部口令（请求头 X-Gateway-Internal-Token，审计 Z-090）。
     * gateway_token_enforce=false（默认）时缺口令 / 口令不对只记 warning 不拒绝，等网关侧带上之后再打开；
     * 打开后本服务没配口令也一律拒绝。见 Http\Middleware\RequireGatewayToken。
     */
    'gateway_token' => (string) env('GATEWAY_INTERNAL_TOKEN', ''),
    'gateway_token_enforce' => filter_var(env('GATEWAY_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),

    /*
     * 发布器回报进度/收尾时调用的是本服务自己的 import-runs 接口（保持原网关↔ai-service 契约不变）。
     * 默认走本机回环；内部调用带 X-Ai-Internal-Token，网关透传层不会转发这个头。
     */
    'self_url' => rtrim(env('AI_SELF_URL', 'http://127.0.0.1:'.env('SERVICE_PORT', '9213')), '/'),
    'internal_token' => (string) env('AI_INTERNAL_TOKEN', ''),
    // 与 users/company-service 共享（上游 9a87983b 起 GET /companies/{id} 要 Bearer；取企业名改走 internal/companies/{id}/summary）
    'internal_service_token' => (string) env('INTERNAL_SERVICE_TOKEN', ''),

    /*
     * 演示数据：只走 forms / workflow 的公开接口，靠本服务的账本表 ai_demo_instances
     * 区分演示与真实数据（见 Publish\DemoData\DemoDataSeeder）。默认关闭，5174 打开。
     */
    'demo_data_enabled' => filter_var(env('AI_DEMO_DATA_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
     * 演示数据要不要冒用真实成员的身份（审计 Z-048）。默认 false：
     *   - 创建人 / 发起人一律是触发演示数据的操作人本人；
     *   - 审批只自动办理「审批人就是操作人本人」的待办，其余停在审批中，由真人处理。
     * true = 旧行为：随机挑成员当创建人，并以各审批人的身份把流程自动走完（审批意见会标明是演示数据）。
     */
    'demo_impersonate_members' => filter_var(env('AI_DEMO_IMPERSONATE_MEMBERS', false), FILTER_VALIDATE_BOOL),

    /*
     * 发布 / 同步 / 导入 / 放弃导入之前，核对操作人在平台上是否本来就有「搭建系统」的权限
     * （企业超管，或被授予了 formDesignerMaintain 的管理员）。发布器是带着信任头直写各原子服务的，
     * 不经过网关的角色检查；不核对的话，被授予 AI 工作台 editor 的普通员工就能建系统、建流程、建数据流（审计 Z-048）。
     * 只在 phpunit 里关掉（老用例不扮演 company-service 的权限接口）。
     */
    'publish_require_build_perm' => filter_var(env('AI_PUBLISH_REQUIRE_BUILD_PERM', true), FILTER_VALIDATE_BOOL),

    /*
     * 报告 Word 页脚二维码指向的手机端查看页，`{id}` 换成报告 id。
     * 例：https://<你的域名>/report-view?id={id}。留空则页脚不印二维码。
     */
    'report_view_url' => (string) env('AI_REPORT_VIEW_URL', ''),

    // 数据报告是否全企业可见。默认 false：只有生成者本人和 AI 管理员能看 / 导出（审计 Z-089）
    'report_shared_in_company' => filter_var(env('AI_REPORT_SHARED_IN_COMPANY', false), FILTER_VALIDATE_BOOL),
];
