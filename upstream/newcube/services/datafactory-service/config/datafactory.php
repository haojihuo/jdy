<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 输出结果表物理存储
    |--------------------------------------------------------------------------
    |
    | tenant_mysql：df_rt_* 建在 company_{id} 库（多租户默认）
    | main_mysql：与主库同连接（单库/测试/私有化）
    |
    */
    'result_storage' => env('DF_RESULT_STORAGE', 'tenant_mysql'),

    /** 测试/生产是否强制要求 X-Company-Id（缺省则 400，不回落默认企业） */
    'require_company_header' => (bool) env('DF_REQUIRE_COMPANY_HEADER', false),

    /** oss-service 基址（注册/删除文件导入引用时调用） */
    'oss_url' => rtrim(env('ATOMIC_OSS_URL', 'http://127.0.0.1:9109'), '/'),

    /** company-service 基址（读取套餐模块额度上限） */
    'company_url' => rtrim(env('ATOMIC_COMPANY_URL', 'http://127.0.0.1:9107'), '/'),

    /** 调用 company-service 的超时（秒） */
    'company_timeout' => (int) env('ATOMIC_COMPANY_TIMEOUT', 5),

    /** forms-service 基址（CUBE 栏目 Schema / 实例） */
    'forms_url' => rtrim(env('ATOMIC_FORMS_URL', 'http://127.0.0.1:9102'), '/'),

    /** 调用 forms-service 的超时（秒） */
    'forms_timeout' => (int) env('ATOMIC_FORMS_TIMEOUT', 15),

    /** CUBE designer preview row cap */
    'cube_preview_limit' => (int) env('DF_CUBE_PREVIEW_LIMIT', 20),

    /** CUBE materialize page size (forms instances max 100) */
    'cube_query_page_size' => (int) env('DF_CUBE_QUERY_PAGE_SIZE', 100),

    /** CUBE materialize hard cap to avoid unbounded memory */
    'cube_query_max_rows' => (int) env('DF_CUBE_QUERY_MAX_ROWS', 50000),

    /*
    |--------------------------------------------------------------------------
    | Dedicated cron server sync (timingtask via POST /Api.addfactorymessage)
    |--------------------------------------------------------------------------
    |
    | When enabled, saving a flow schedule upserts the remote timingtask and
    | local data-factory:run-schedules must not fire (avoid double runs).
    | Callback auth is X-Cron-Secret only; never put the secret in the task URL.
    |
    */
    'cron' => [
        'sync_enabled' => (bool) env('CRON_SYNC_ENABLED', false),
        'server_base_url' => rtrim((string) env('CRON_SERVER_BASE_URL', ''), '/'),
        // Deprecated: addfactorymessage now uses the caller's Authorization header.
        'server_token' => (string) env('CRON_SERVER_TOKEN', ''),
        'server_timeout' => (int) env('CRON_SERVER_TIMEOUT', 10),
        'callback_base_url' => rtrim((string) env('CRON_CALLBACK_BASE_URL', ''), '/'),
        'callback_secret' => (string) env('CRON_CALLBACK_SECRET', ''),
        'callback_allow_ips' => (string) env('CRON_CALLBACK_ALLOW_IPS', ''),
    ],

];
