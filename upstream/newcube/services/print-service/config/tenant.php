<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tenant database-per-company (CRUD services)
    |--------------------------------------------------------------------------
    |
    | 与 company-service 命名一致：company_{company_id}
    | 本服务不负责建库，仅负责在已存在的租户库上执行业务 CRUD。
    |
    */
    'enabled' => (bool) env('TENANT_DB_ENABLED', false),
    'db_prefix' => env('TENANT_DB_PREFIX', 'company_'),

    /*
    |--------------------------------------------------------------------------
    | Per-App Physical Isolation (方案 B1：公司一库，应用分表)
    |--------------------------------------------------------------------------
    |
    | 开启后，打印模板索引表/Mongo 集合在「公司库内」按应用 system_id 拆分：
    |   system_{app_id}_print_templates
    |
    | 默认关闭，保证旧链路（单表多应用）行为不变。
    |
    */
    'app_db_enabled' => (bool) env('TENANT_APP_DB_ENABLED', false),
    'app_table_prefix' => env('TENANT_APP_TABLE_PREFIX', 'system_'),

    'mysql_template_connection' => env('TENANT_MYSQL_TEMPLATE_CONNECTION', 'mysql'),
    'mongodb_enabled' => (bool) env('TENANT_MONGODB_ENABLED', true),
    'mongodb' => [
        'host' => env('MONGODB_HOST', '127.0.0.1'),
        'port' => (int) env('MONGODB_PORT', 27017),
        'username' => env('MONGODB_USERNAME'),
        'password' => env('MONGODB_PASSWORD'),
        'auth_db' => env('MONGODB_AUTHENTICATION_DATABASE', 'admin'),
    ],
];
