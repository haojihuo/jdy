<?php

return [

    /*
    | local  — 进程内 LowCode 服务（默认开发）
    | remote — HTTP 调用独立原子微服务与编排服务
    */
    'mode' => env('ATOMIC_MODE', 'local'),

    'metadata_url' => rtrim(env('ATOMIC_METADATA_URL', 'http://metadata-nginx'), '/'),

    'forms_url' => rtrim(env('ATOMIC_FORMS_URL', 'http://forms-nginx'), '/'),

    'workflow_url' => rtrim(env('ATOMIC_WORKFLOW_URL', 'http://workflow-nginx'), '/'),

    'rules_url' => rtrim(env('ATOMIC_RULES_URL', 'http://rules-nginx'), '/'),

    'users_url' => rtrim(env('ATOMIC_USERS_URL', 'http://users-nginx'), '/'),

    'company_url' => rtrim(
        env('ATOMIC_COMPANY_URL', env('ATOMIC_COMPANY_URL', 'http://company-nginx')),
        '/'
    ),

    'orders_url' => rtrim(env('ATOMIC_ORDERS_URL', 'http://orders-nginx'), '/'),

    'oss_url' => rtrim(env('ATOMIC_OSS_URL', 'http://oss-nginx'), '/'),

    'orchestration_url' => rtrim(env('ATOMIC_ORCHESTRATION_URL', 'http://orchestration-nginx'), '/'),

    'data_factory_url' => rtrim(env('ATOMIC_DATAFACTORY_URL', 'http://datafactory-nginx'), '/'),

    // Shared with datafactory-service: GET scheduled-run X-Cron-Secret (never in URL).
    // 套餐到期提醒：修改使用时间后通知 crontab 按「当前到期时间 − 触发节点」重建定时任务
    'crontab_url' => rtrim((string) env('ATOMIC_CRONTAB_URL', 'https://crontab.jdyclouds.com'), '/'),

    'data_factory_cron_callback_secret' => (string) env('CRON_CALLBACK_SECRET', ''),
    'data_factory_cron_callback_allow_ips' => (string) env('CRON_CALLBACK_ALLOW_IPS', ''),

    // 打印模板原子服务（直连代理 print-templates / print-template-presets；宿主机联调常用 http://127.0.0.1:9112）
    'print_url' => rtrim(env('ATOMIC_PRINT_URL', 'http://print-nginx'), '/'),

];
