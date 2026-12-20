<?php

/*
 * 合作伙伴服务配置，全部来自 .env。契约见 product/13-合作伙伴研发契约.md（§1 常量、§2 请求头）。
 *
 *   PARTNER_GATEWAY_TOKEN   入站：网关转发 /api/v1/partner/** 时带 X-Partner-Gateway-Token（jdy2.conf 的 JDY2_PARTNER_GATEWAY_TOKEN）
 *   PARTNER_INTERNAL_TOKEN  入站：各服务调 /api/v1/internal/partner/** 时带 X-Partner-Internal-Token（JDY2_PARTNER_INTERNAL_TOKEN）
 *   PARTNER_BILLING_CALLBACK_TOKEN  入站（X1，R1 P1-5）：billing 的支付结果回调 /internal/partner/billing-callback 只认这把
 *                           （JDY2_PARTNER_BILLING_CALLBACK_TOKEN，只有 billing 和本服务有）；公共内部口令进不了回调
 *   BILLING_URL / BILLING_INTERNAL_TOKEN  出站：调 billing 内部接口（X-Billing-Internal-Token）。X1 起这里写的是
 *                           billing 的伙伴专用口令 JDY2_BILLING_PARTNER_TOKEN（伙伴资金 / 权益接口只认它）
 *   PARTNER_DUAL_REVIEW_POST  资金类双人审核的审核岗编码（X1，R1 P1-4），默认 PARTNER_REVIEW；空 = 不限岗位（只要求平台管理员、两人不同）
 *   PARTNER_DELEGATION_ENABLED / PARTNER_SANDBOX_ENABLED  Z11 的两个开关，默认 false
 */

$ids = static fn (string $raw): array => array_values(array_filter(array_map('intval', explode(',', $raw)), static fn (int $v): bool => $v > 0));

return [
    'gateway_token' => trim((string) env('PARTNER_GATEWAY_TOKEN', '')),
    'internal_token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),
    // billing 回调专用（见文件头）
    'billing_callback_token' => trim((string) env('PARTNER_BILLING_CALLBACK_TOKEN', '')),

    // 资金类双人审核（DualReview::MONEY_ACTIONS）：发起人（非系统）与审核人都必须是这个审核岗（pf_review_posts.code）的成员
    'dual_review_post' => trim((string) env('PARTNER_DUAL_REVIEW_POST', 'PARTNER_REVIEW')),

    'delegation_enabled' => filter_var(env('PARTNER_DELEGATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'sandbox_enabled' => filter_var(env('PARTNER_SANDBOX_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // 平台企业（不能申请伙伴，P1 §2.1）与身份桥企业，和 billing 同值
    // 系统发起的 billing 资金操作（退出结算的冻结 / 解冻 / 转出）的操作人：billing 要求 operator_id ≥ 1。填平台的系统账号 user_id
    'system_operator_id' => (int) env('PARTNER_SYSTEM_OPERATOR_ID', 1),
    'platform_company_ids' => $ids(trim((string) env('PARTNER_PLATFORM_COMPANY_IDS', '')) !== '' ? (string) env('PARTNER_PLATFORM_COMPANY_IDS') : (string) env('PLATFORM_COMPANY_ID', '1')),
    'bridge_company_ids' => $ids((string) env('PARTNER_BRIDGE_COMPANY_IDS', '')),

    // 关联识别信号哈希的盐（K 包）：E 夜间任务对手机号 / 法人 / 信用代码做加盐 SHA-256，只存哈希。为空退回 APP_KEY
    'signal_salt' => trim((string) env('PARTNER_SIGNAL_SALT', '')),

    // ---- 出站：billing ----
    'billing' => [
        'url' => rtrim((string) env('BILLING_URL', 'http://127.0.0.1:9225'), '/'),
        'internal_token' => trim((string) env('BILLING_INTERNAL_TOKEN', '')),
        'timeout' => max(1, (int) env('BILLING_TIMEOUT', 8)),
    ],

    // ---- 出站：通知（Z16）。地址由部署脚本写，I 包实现另一端；为空 = 该通道未配置，只记状态不报错 ----
    'notify' => [
        // crontab 内部单人站内信：POST {company_id, user_id, title, content, link}
        'inbox_url' => trim((string) env('PARTNER_NOTIFY_INBOX_URL', '')),
        // users-service 内部通知短信：POST {user_id|phone, template, vars, bill_company_id?}
        'sms_url' => trim((string) env('PARTNER_NOTIFY_SMS_URL', '')),
        // 两个内部接口都认平台公共内部口令 X-Internal-Service-Token（INTERNAL_SERVICE_TOKEN）
        'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
        'timeout' => max(1, (int) env('PARTNER_NOTIFY_TIMEOUT', 5)),
        'max_tries' => 3,
        // 站内信单独多试几次：消息中心带去重，重试不会重复；间隔（分钟）用完为止，合计约 4 小时
        'inbox_max_tries' => 6,
        'retry_minutes' => [1, 5, 15, 60, 180],
        // 同一人同一事件多少分钟内合并（P6 B.5.2）
        'merge_minutes' => 10,
        // 夜间短信延后（北京时间，含头不含尾）
        'quiet_start' => 22,
        'quiet_end' => 8,
        'mail_from' => (string) env('PARTNER_MAIL_FROM', env('MAIL_FROM_ADDRESS', '')),
    ],

    // ---- 出站：oss（文件代理） ----
    // 文件代理：平台管理员是否可读任意企业文件（E 的投诉证据等尚未登记到 pt_files）；false = 只能读审核关联文件与 pt_files 登记过的文件
    'files' => [
        'admin_any' => filter_var(env('PARTNER_FILES_ADMIN_ANY', true), FILTER_VALIDATE_BOOL),
    ],

    'oss' => [
        'url' => rtrim((string) env('OSS_SERVICE_URL', 'http://127.0.0.1:9209'), '/'),
        'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
        // 合同类附件的 /raw 读取口令（oss 的 OSS_RAW_TOKEN）；为空时只走 /content
        'raw_token' => trim((string) env('OSS_RAW_TOKEN', '')),
        'timeout' => max(1, (int) env('OSS_TIMEOUT', 10)),
        'max_bytes' => max(1, (int) env('PARTNER_FILE_MAX_MB', 20)) * 1024 * 1024,
        // 水印字体（TTF/OTF，支持中文时配一个思源黑体之类）；为空用 GD 内置字体，只能写 ASCII
        'watermark_font' => trim((string) env('PARTNER_WATERMARK_FONT', '')),
    ],

    // 跨租户只读库（门槛、通知找人）。租户库名 = 前缀 + 企业号
    'tenant_db_prefix' => (string) env('PARTNER_TENANT_DB_PREFIX', 'jdy2_company_'),
    'ro_enabled' => trim((string) env('PARTNER_RO_DB_PASSWORD', '')) !== '' || filter_var(env('PARTNER_RO_FORCE', false), FILTER_VALIDATE_BOOLEAN),
    // Y：门槛指标读的中心库名跟 central_ro 连接同源（PARTNER_CENTRAL_DB），用户库按 PARTNER_RO_USERS_DB（留空用默认库名）
    'ro_dbs' => array_filter([
        'company' => trim((string) env('PARTNER_CENTRAL_DB', '')),
        'users' => trim((string) env('PARTNER_RO_USERS_DB', '')),
    ]),

    // ---- 生命周期默认值（套餐上没填时用） ----
    'lifecycle' => [
        'remind_days' => [30, 15, 7, 1],
        'renewal_due_days' => 30,      // 到期前多少天发 membership.renewal_due（B 订阅后启动续费流程）
        'autopay_days' => 7,           // 到期前多少天开始尝试自动扣款
        'grace_days' => 15,
        'suspend_days' => 90,
        'deactivated_hold_days' => 30,
        'deposit_hold_days' => 90,     // Z4：保证金退出后冻结 90 天
        'exit_obligation_days' => 30,  // 义务清单默认期限
        'upgrade_deposit_days' => 7,   // 升级待补保证金最多等几天
        'deposit_wallet' => 'DEPOSIT',
        'prepaid_wallet' => 'PREPAID',
        // 自动续费扣款来源顺序（P1 §0.12：预存款 → 现金，不用赠送金）
        'autopay_sources' => ['TYPED:PREPAID', 'MAIN_CASH'],
    ],

    'menu_cache_seconds' => 60,

    // ---- 服务商体系 V2 · 合作等级（product/20 §1.2，N1） ----
    //   PARTNER_TIER_WINDOW_MONTHS           有效推广组织的滚动统计窗口（月），默认 12
    //   PARTNER_TIER_DOWNGRADE_GRACE_DAYS    月度复核发现不达标后，降级通知到生效的宽限天数，默认 30
    //   PARTNER_TIER_COMMISSION_RULES_ROUTE  「合作等级与分成规则」页里给 N2 分成规则页留的入口 routeKey
    'tier' => [
        'window_months' => max(1, (int) env('PARTNER_TIER_WINDOW_MONTHS', 12)),
        'downgrade_grace_days' => max(0, (int) env('PARTNER_TIER_DOWNGRADE_GRACE_DAYS', 30)),
        'commission_rules_route' => trim((string) env('PARTNER_TIER_COMMISSION_RULES_ROUTE', 'platform-manage_partner-commission')),
    ],

    // ---- partner:reset-demo（清空演示数据前的备份目录；目录 700、文件 600） ----
    //   PARTNER_RESET_BACKUP_DIR  默认 storage/app/reset-demo
    'reset_demo' => [
        'backup_dir' => trim((string) env('PARTNER_RESET_BACKUP_DIR', '')),
    ],

    // 上线准备（product/32 C1）：测试里换成 array，不真的连邮件服务器
    'launch' => ['mail_transport' => 'smtp'],
];
