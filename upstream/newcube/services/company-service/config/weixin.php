<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WeChat OA callback public base URL
    |--------------------------------------------------------------------------
    |
    | Builds: {base}/api/v1/weixin/callback?cid={company_id}
    | Production should use the public gateway host (not internal APP_URL).
    |
    */
    'callback_base_url' => rtrim((string) env('WEIXIN_CALLBACK_BASE_URL', env('APP_URL', 'http://127.0.0.1')), '/'),

    /*
    |--------------------------------------------------------------------------
    | WeChat domain-verify public base URL
    |--------------------------------------------------------------------------
    |
    | Builds: {base}/MP_verify_xxx.txt
    | Must be the web host filled into the WeChat console as JS-safe / webpage
    | auth domain, which may differ from the API gateway host.
    |
    */
    'domain_verify_base_url' => rtrim((string) env(
        'WEIXIN_DOMAIN_VERIFY_BASE_URL',
        env('WEIXIN_CALLBACK_BASE_URL', env('APP_URL', 'http://127.0.0.1'))
    ), '/'),

    /*
    |--------------------------------------------------------------------------
    | WeChat Official Account API
    |--------------------------------------------------------------------------
    */
    'api_base_url' => rtrim((string) env('WEIXIN_API_BASE_URL', 'https://api.weixin.qq.com'), '/'),
    'http_timeout' => (int) env('WEIXIN_HTTP_TIMEOUT', 10),
    /** Subtract from expires_in when caching access_token */
    'access_token_skew_seconds' => (int) env('WEIXIN_ACCESS_TOKEN_SKEW', 200),

];
