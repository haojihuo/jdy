<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 运行模式：modular-monolith（当前仓库）或拆分为独立服务时改为 remote
    |--------------------------------------------------------------------------
    */
    'mode' => env('MICROSERVICES_MODE', 'modular-monolith'),

    /*
    |--------------------------------------------------------------------------
    | 各引擎在 Nacos 中的服务名（拆分微服务后用于服务发现与路由）
    |--------------------------------------------------------------------------
    */
    'nacos_services' => [
        'metadata' => env('NACOS_SERVICE_METADATA', 'newcube-metadata'),
        'forms' => env('NACOS_SERVICE_FORMS', 'newcube-forms'),
        'workflow' => env('NACOS_SERVICE_WORKFLOW', 'newcube-workflow'),
        'rules' => env('NACOS_SERVICE_RULES', 'newcube-rules'),
        'users' => env('NACOS_SERVICE_USERS', 'newcube-users'),
        'company' => env('NACOS_SERVICE_COMPANY', env('NACOS_SERVICE_COMPANYS', 'newcube-company')),
        'orders' => env('NACOS_SERVICE_ORDERS', 'newcube-orders'),
        'oss' => env('NACOS_SERVICE_OSS', 'newcube-oss'),
        'gateway' => env('NACOS_SERVICE_GATEWAY', 'newcube-api'),
    ],

    /*
    |--------------------------------------------------------------------------
    | 同进程内 URL（单体时指向本应用 APP_URL）
    |--------------------------------------------------------------------------
    */
    'internal_base' => env('MICROSERVICES_INTERNAL_BASE', env('APP_URL', 'http://localhost')),

];
