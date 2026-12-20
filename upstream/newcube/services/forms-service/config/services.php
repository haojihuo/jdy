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

    'workflow' => [
        // 宝塔同机部署默认：http://127.0.0.1:9103（workflow-service 站点端口）
        // Docker Compose 内请设 WORKFLOW_SERVICE_URL=http://workflow-nginx
        // 注意：.env 里写空字符串会覆盖默认值，这里再兜底一次
        'url' => (static function (): string {
            $url = trim((string) env('WORKFLOW_SERVICE_URL', env('ATOMIC_WORKFLOW_URL', 'http://127.0.0.1:9103')));

            return $url !== '' ? $url : 'http://127.0.0.1:9103';
        })(),
        'timeout' => (int) env('WORKFLOW_SERVICE_TIMEOUT', 15),
    ],

    // 企业消息推送引擎（独立服务）。未配置 url 时保存后不发提醒，不影响表单落库。
    'crontab' => [
        'url' => rtrim(trim((string) env('CRONTAB_API_BASE_URL', '')), '/'),
        'timeout' => (int) env('CRONTAB_TIMEOUT', 20),
        'authorization' => trim((string) env('CRONTAB_AUTHORIZATION', '')),
        'recipient_limit' => (int) env('CRONTAB_RECIPIENT_LIMIT', 500),
    ],

    // 解析 C 类接收人（全员 / 部门）时走企业组织接口
    'company' => [
        'url' => (static function (): string {
            $url = trim((string) env('ATOMIC_COMPANY_URL', env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9107')));

            return $url !== '' ? rtrim($url, '/') : 'http://127.0.0.1:9107';
        })(),
        'timeout' => (int) env('ATOMIC_COMPANY_TIMEOUT', 15),
    ],

];
