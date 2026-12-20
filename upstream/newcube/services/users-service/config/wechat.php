<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WeChat Official Account (web OAuth2)
    |--------------------------------------------------------------------------
    |
    | AppID / AppSecret are loaded per company_id from company-service
    | GET /api/v1/internal/weixin-credentials. This file only keeps OAuth defaults.
    |
    */

    'official_account' => [
        'timeout' => (int) env('WECHAT_OA_API_TIMEOUT', 10),
        'oauth_scope' => env('WECHAT_OA_OAUTH_SCOPE', 'snsapi_userinfo'),
    ],

    /*
    |--------------------------------------------------------------------------
    | 微信开放平台 · 网站应用（PC 扫码登录 / 绑定）
    |--------------------------------------------------------------------------
    */
    'open_platform' => [
        'app_id' => env('WECHAT_OPEN_APP_ID'),
        'secret' => env('WECHAT_OPEN_APP_SECRET'),
        'timeout' => (int) env('WECHAT_OPEN_API_TIMEOUT', 10),
    ],

];
