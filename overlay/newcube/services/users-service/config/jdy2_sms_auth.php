<?php

/**
 * jdy2 overlay 新增文件（SL 包：短信验证码登录 / 短信找回密码）。
 *
 * 全部从 users-service 的 .env 读；键名与 jdy2.conf 的对应关系见 product/mobile-handoff/SL.md。这里不放任何口令。
 * 短信通道本身沿用上游 config/sms.php（SMS_DRIVER=smsbao + SMS_BAO_USER / SMS_BAO_PASSWORD），本文件不重复。
 */
$bool = static fn (string $key, bool $default): bool => filter_var(env($key, $default), FILTER_VALIDATE_BOOL);
$int = static function (string $key, int $default, int $min = 1): int {
    $v = env($key);

    return is_numeric($v) ? max($min, (int) $v) : $default;
};

return [
    // 两个功能开关，默认都关。关着时对应接口回 403 SMS_FEATURE_DISABLED，GET /auth/sms/options 告诉前端不显示入口。
    'login_enabled' => $bool('JDY2_SMS_LOGIN', false),
    'reset_enabled' => $bool('JDY2_SMS_RESET_PASSWORD', false),
    // 短信注册（PR2 包，服务商推广）：跟随 JDY2_REGISTER_MODE（closed | invite_only | open，默认 closed）。
    // 只认 invite_only / open 两个值为「开」；邀请票据的校验在网关（Jdy2PublicAuthFlowGuard），这里只管总开关。
    'register_enabled' => in_array(strtolower(trim((string) env('JDY2_REGISTER_MODE', 'closed'))), ['invite_only', 'open'], true),

    // 验证码：固定 6 位、5 分钟有效、同一条最多错 5 次（错满即作废）。这几项是安全底线，只允许往更严的方向调。
    'code_ttl_seconds' => min(300, $int('JDY2_SMS_CODE_TTL_SECONDS', 300, 60)),
    'max_verify_attempts' => min(5, $int('JDY2_SMS_MAX_VERIFY_ATTEMPTS', 5)),

    // 发码频控（四道，任何一道超了都回 429；手机号是否注册走的是同一套计数，不会因此露出差别）：
    'resend_seconds' => max(60, $int('JDY2_SMS_RESEND_SECONDS', 60)),      // 同一手机号两次发送的最小间隔（两个场景合计）
    'mobile_daily_max' => $int('JDY2_SMS_MOBILE_DAILY_MAX', 10),           // 同一手机号滚动 24 小时最多几条
    'ip_hourly_max' => $int('JDY2_SMS_IP_HOURLY_MAX', 20),                 // 同一来源 IP 滚动 1 小时最多几条
    'verify_ip_hourly_max' => $int('JDY2_SMS_VERIFY_IP_HOURLY_MAX', 60),   // 同一来源 IP 1 小时内最多验错几次（撞码 / 换号撞）
    // 同一手机号滚动 24 小时内最多验错几次（两个场景合计、跨验证码累计；未注册号码同样计数）。到了就冻结该号的短信登录 / 找回 24 小时，
    // 发码和验码都回 429 SMS_MOBILE_LOCKED。防的是换 IP 慢速撞码：没有它时一个号每天 10 条码 × 5 次 = 50 次猜测。
    'mobile_verify_daily_max' => $int('JDY2_SMS_MOBILE_VERIFY_DAILY_MAX', 10),
    // IP 频控的 IPv6 按 /64 分桶（SmsAuthService::ipBucket），IPv4 按整个地址，不用配置。

    // 不允许「只凭短信」进入的企业（逗号分隔企业编号，默认平台企业 1）：短信登录的企业列表里不出现它们；
    // 这些企业的成员也不能用短信找回密码（回 403 SMS_RESET_NOT_ALLOWED，请联系平台管理员）。写成空串 = 不排除。
    'exclude_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('JDY2_SMS_LOGIN_EXCLUDE_COMPANIES', '1'))))),

    // 验证码登录第一步通过后发的一次性票据（选企业用），有效秒数
    'ticket_ttl_seconds' => min(600, $int('JDY2_SMS_LOGIN_TICKET_TTL', 300, 60)),

    // 只写日志的 log 驱动算不算「通道已开通」。只给本地联调用：生产环境（APP_ENV=production）无论怎么配都不算。
    'allow_log_channel' => $bool('JDY2_SMS_ALLOW_LOG_CHANNEL', false),

    // 真正调短信通道放到响应发出之后（php-fpm 下 fastcgi_finish_request 之后）：
    // 已注册 / 未注册的号码响应时间一致，不能靠计时区分。测试里关掉以便同步断言。
    'send_after_response' => $bool('JDY2_SMS_SEND_AFTER_RESPONSE', true),

    // 验证码记录保留几天（之后发码时顺手清理）；审计日志保留几天
    'code_retention_days' => $int('JDY2_SMS_CODE_RETENTION_DAYS', 2),
    'audit_retention_days' => $int('JDY2_SMS_AUDIT_RETENTION_DAYS', 180),
];
