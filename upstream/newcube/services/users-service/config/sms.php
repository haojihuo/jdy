<?php

return [
    /**
     * log   = 仅写日志（本地开发）
     * smsbao = 短信宝 HTTP 接口（生产）
     */
    'driver' => env('SMS_DRIVER', 'log'),

    /**
     * 固定验证码（仅联调/测试）。设置后发送与校验均使用该码，禁止在生产环境配置。
     */
    'fixed_code' => env('SMS_FIXED_CODE'),

    /** 验证码有效秒数，默认 300 秒（5 分钟） */
    'code_ttl_seconds' => (int) env('SMS_CODE_TTL_SECONDS', 300),

    'resend_interval_seconds' => (int) env('SMS_RESEND_INTERVAL_SECONDS', 60),

    /** 同一条验证码允许的错误次数，达到后立即失效 */
    'max_verify_attempts' => (int) env('SMS_MAX_VERIFY_ATTEMPTS', 5),

    'smsbao' => [
        'endpoint' => env('SMS_BAO_ENDPOINT', 'http://api.smsbao.com/sms'),
        'user' => env('SMS_BAO_USER', ''),
        /**
         * 短信宝 API 的 p 参数：通常为短信宝登录密码的 MD5（32 位小写），
         * 与短信宝后台「API 接口」说明一致。
         */
        'password' => env('SMS_BAO_PASSWORD', ''),
        'signature' => env('SMS_BAO_SIGNATURE', '天津盛世安泰科技'),
        'timeout' => (int) env('SMS_BAO_TIMEOUT', 10),
    ],
];
