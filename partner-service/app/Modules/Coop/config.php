<?php

/*
 * D 包（名录、主页、合作、公海、新客线索、对话）的部署级配置，CoopServiceProvider 合并为 config('coop')。
 * 业务规则（时限、上限、权重、分配规则）不放这里，放 pd_config 表由平台后台改（默认值见 Support/Cfg.php）。
 * 只写键名与默认地址，不写任何口令值（契约 §10.4）。
 */
return [
    // 中心库只读账号（契约 §1 jdy2_partner_ro）。新客线索扫描、搜索企业取企业名用。
    'ro' => [
        'host' => env('PARTNER_RO_DB_HOST', env('DB_HOST', '127.0.0.1')),
        'port' => env('PARTNER_RO_DB_PORT', env('DB_PORT', '3306')),
        'socket' => env('PARTNER_RO_DB_SOCKET', env('DB_SOCKET', '')),
        'username' => env('PARTNER_RO_DB_USERNAME', 'jdy2_partner_ro'),
        'password' => env('PARTNER_RO_DB_PASSWORD', ''),
        // 连接默认库 = 中心库（company-service 主库）；查询都带库名前缀
        'central_db' => env('PARTNER_CENTRAL_DB', env('PARTNER_RO_DB_DATABASE', 'jdy2_newcube_company')),
        // users-service 库（取注册人手机）；只读账号没有权限时留空，降级只用 companies.contact
        'users_db' => env('PARTNER_RO_USERS_DB', 'jdy2_newcube_users'),
    ],
    // 企业套餐权益（partner_outreach_weekly，Z7）
    'billing' => [
        'url' => env('BILLING_URL', 'http://127.0.0.1:9225'),
        'token' => env('BILLING_INTERNAL_TOKEN', ''),
    ],
    // 平台企业 id（I 的 24 写 PLATFORM_COMPANY_ID；多个用 PARTNER_PLATFORM_COMPANY_IDS 逗号分隔）（新客线索不扫平台企业；平台客服 = 平台企业成员）
    'platform_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('PARTNER_PLATFORM_COMPANY_IDS', env('PLATFORM_COMPANY_ID', '1')))))),
    // 前端跳转用的相对路径（通知、待办里的 link）
    'links' => [
        'company_coop' => '/service-provider/cooperations',
        'partner_customers' => '/partner-center/customers',
        'partner_pool' => '/partner-center/pool',
        'partner_profile' => '/partner-center/profile',
        'admin_directory' => '/platform-manage/partner-directory',
        'admin_leads' => '/platform-manage/partner-leads',
        'admin_coop' => '/platform-manage/partner-coop',
    ],
    // 资质、案例、附件的展示地址前缀（A 的文件代理，契约 §3 /api/v1/partner/files）
    'file_url' => env('PARTNER_FILE_PROXY_PATH', '/api/v1/partner/files'),
];
