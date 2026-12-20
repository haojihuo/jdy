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
    'mysql_template_connection' => env('TENANT_MYSQL_TEMPLATE_CONNECTION', 'mysql'),
    // 按系统应用分表的表名前缀，最终形如 system_{systemId}_approval_flows（与表单定义一致）
    'app_table_prefix' => env('TENANT_APP_TABLE_PREFIX', 'system_'),
    'mongodb_enabled' => (bool) env('TENANT_MONGODB_ENABLED', true),
    'mongodb' => [
        'host' => env('MONGODB_HOST', '127.0.0.1'),
        'port' => (int) env('MONGODB_PORT', 27017),
        'username' => env('MONGODB_USERNAME'),
        'password' => env('MONGODB_PASSWORD'),
        'auth_db' => env('MONGODB_AUTHENTICATION_DATABASE', 'admin'),
    ],
];
