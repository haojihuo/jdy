<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tenant Database Naming
    |--------------------------------------------------------------------------
    |
    | 租户库统一命名规则：
    | company_{company_id}
    |
    */
    'db_prefix' => env('TENANT_DB_PREFIX', 'company_'),

    /*
    |--------------------------------------------------------------------------
    | Per-App Physical Isolation (方案 B1：公司一库，应用分表)
    |--------------------------------------------------------------------------
    |
    | 开启后，系统应用栏目在「公司库内」按应用 system_id 拆分到独立表：
    |   system_{app_id}_columns
    | 注册表 system_apps 仍保留为共享表（列出本公司全部应用）。
    |
    | 默认关闭，保证旧链路（单表多应用）行为不变；历史数据迁移分阶段进行。
    |
    */
    'app_db_enabled' => (bool) env('TENANT_APP_DB_ENABLED', false),
    'app_table_prefix' => env('TENANT_APP_TABLE_PREFIX', 'system_'),

    /*
    |--------------------------------------------------------------------------
    | Provision Lock
    |--------------------------------------------------------------------------
    |
    | 同公司并发建库时的互斥锁时长（秒）。
    | 例如两个请求同时触发 provision，只允许一个执行。
    |
    */
    'lock_ttl' => (int) env('TENANT_DB_LOCK_TTL', 60),

    /*
    |--------------------------------------------------------------------------
    | Template Connections
    |--------------------------------------------------------------------------
    |
    | MySQL 采用 mysql 连接作为模板，动态替换 database。
    | Mongo 使用单独的连接参数（host/port/username/password/auth_db）构建驱动连接。
    |
    */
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

