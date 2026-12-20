<?php

/**
 * jdy2 overlay 新增文件（合作伙伴 I 包；契约 product/13 §6.5、Z16）：内部通知短信接口的配置。
 * .env 由 server/apply-overlay.sh 从 jdy2.conf 写（JDY2_PARTNER_NOTIFY_TOKEN → PARTNER_NOTIFY_TOKEN）。
 *
 * 短信通道本身沿用上游 config/sms.php（SMS_DRIVER=smsbao + SMS_BAO_USER / SMS_BAO_PASSWORD）：
 * 驱动不是 smsbao、或账号口令没填 = 「通道未配置」，接口返回 {sent:false, reason:'NOT_CONFIGURED'}，不报错。
 */
$templates = json_decode((string) env('NOTIFY_SMS_TEMPLATES', '{}'), true);

return [
    // 调用方（partner-service 的 partner:notify-dispatch）带的口令，请求头 X-Notify-Token。为空 = 接口一律 403（fail-closed）。
    'token' => trim((string) env('PARTNER_NOTIFY_TOKEN', '')),

    // 模板：code => 正文（{变量} 占位，签名【…】由接口按 sms.smsbao.signature 自动加在最前）。
    // 短信通道对「通知类」短信要求报备模板，上线前把报备过的正文按 code 写进 .env 的 NOTIFY_SMS_TEMPLATES（JSON）。
    // 没有对应 code 时用 default。
    'templates' => (is_array($templates) ? array_filter($templates, 'is_string') : []) + [
        'default' => '{title}，请登录平台查看详情。',
    ],

    // 每个变量值最多多少字（防止调用方把整段正文塞进变量里，超长短信按条数计费）
    'var_max_chars' => (int) env('NOTIFY_SMS_VAR_MAX_CHARS', 40),
    // 整条短信（含签名）最多多少字，超出截断
    'max_chars' => (int) env('NOTIFY_SMS_MAX_CHARS', 300),
    // 同一手机号每小时最多发几条（口令泄露时的止损线）
    'per_phone_hourly' => (int) env('NOTIFY_SMS_PER_PHONE_HOURLY', 10),
];
