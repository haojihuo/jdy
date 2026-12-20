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
    | 开启后，系统应用的栏目/表单/实例数据在「公司库内」按应用 system_id 拆分到独立表/集合：
    |   system_{app_id}_columns
    |   system_{app_id}_form_definitions
    |   system_{app_id}_form_instances_index
    |   （Mongo 集合同名前缀：system_{app_id}_form_schemas / _form_instances / _form_instance_lines）
    |
    | 默认关闭，保证旧链路（单表多应用）行为不变；切换读写与历史数据迁移分阶段进行。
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
