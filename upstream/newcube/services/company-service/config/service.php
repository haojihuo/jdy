<?php

return [
    'capability' => env('SERVICE_CAPABILITY', 'company'),

    /*
    | 平台公司（开发者/运营方）在控制库 companies 表中的 id。
    | 本地各环境在 .env 自行配置；0 表示未配置。
    */
    'platform_company_id' => (int) env('PLATFORM_COMPANY_ID', 0),
];
