<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'forms' => [
        'url' => rtrim(env('ATOMIC_FORMS_URL', 'http://forms-nginx'), '/'),
    ],

    'company' => [
        'url' => rtrim(env('ATOMIC_COMPANY_URL', 'http://company-nginx'), '/'),
    ],

    'gotenberg' => [
        'url' => rtrim(env('GOTENBERG_URL', 'http://localhost:3000'), '/'),
    ],

    'print' => [
        // 逗号分隔的允许图片域名（不含协议）；空则渲染阶段拒绝远程图片
        'image_host_allowlist' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('PRINT_IMAGE_HOST_ALLOWLIST', ''))
        ))),
    ],

];
