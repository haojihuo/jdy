<?php

/*
 * PV · 服务商推广视频（契约 product/19 §4；方案 product/18 §2.1）。全部来自 .env，只写键名，不写任何口令值。
 *
 *   PARTNER_PROMO_VIDEO_ENABLED   总开关，默认 false：接口一律 403 FEATURE_DISABLED（帧印回调与签名下载除外，见下），菜单不下发
 *   PROMO_ZHENYIN_BASE_URL        帧印 API 地址（正式域名，https://video.<主域名>），不带 /v1
 *   PROMO_ZHENYIN_API_KEY         帧印平台租户的 API Key（zy_live_...，jianji/deploy/init-platform-tenant.sh 生成）
 *   PROMO_ZHENYIN_WEBHOOK_SECRET  帧印平台租户的 webhook_secret（whsec_...），回调验签用
 *   PROMO_CALLBACK_BASE           帧印回调我们的公网地址前缀（https://<主域名>），回调路径固定 /api/v1/partner-public/promo/zhenyin/webhook；
 *                                 为空 = 不传 callback_url，只靠轮询
 *   PROMO_EDITOR_RETURN_URL       编辑器发布后跳回的平台页（https://<主域名>/platform-manage/partner-promo-templates）；
 *                                 帧印侧要把它的 origin 写进 EDITOR_RETURN_ORIGINS，为空 = 不传 return_url
 *   PROMO_DAILY_RENDER_LIMIT      每个服务商每天实际渲染次数（复用已有成片不计），默认 10
 *   PROMO_UPLOAD_MB               平台「新建模板」直接上传底片的大小上限（MB），默认 20，= jdy2.conf 的 JDY2_PROMO_UPLOAD_MB（30-partner-promo.sh 写入，
 *                                 同时决定 partner 池 / 站点的上传上限）；前端据此先校验，超出给明确提示（F3）
 *   PROMO_STORAGE                 成片存储：local（默认，storage/app/promo）/ oss（阿里云 OSS，见 oss.*）
 *   PROMO_RETENTION_DAYS          成片保留天数，默认 90；过期删文件，可一键重新生成
 *   PROMO_DOWNLOAD_TTL            下载签名链接有效秒数，默认 600
 *   PROMO_DOWNLOAD_BASE           签名下载链接的前缀（默认相对路径 /api/v1/partner-public/promo/files，浏览器同源访问）
 */
return [
    'enabled' => filter_var(env('PARTNER_PROMO_VIDEO_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'zhenyin' => [
        'base_url' => rtrim((string) env('PROMO_ZHENYIN_BASE_URL', ''), '/'),
        'api_key' => trim((string) env('PROMO_ZHENYIN_API_KEY', '')),
        'webhook_secret' => trim((string) env('PROMO_ZHENYIN_WEBHOOK_SECRET', '')),
        'timeout' => max(1, (int) env('PROMO_ZHENYIN_TIMEOUT', 20)),
        // 上传底片 / Logo 的超时（大文件）
        'upload_timeout' => max(10, (int) env('PROMO_ZHENYIN_UPLOAD_TIMEOUT', 600)),
        // 拉回成片的超时与大小上限
        'fetch_timeout' => max(10, (int) env('PROMO_ZHENYIN_FETCH_TIMEOUT', 600)),
        'max_output_mb' => max(1, (int) env('PROMO_MAX_OUTPUT_MB', 300)),
        // 回调验签：时间戳允许的偏差（秒），超出视为重放
        'webhook_tolerance' => max(30, (int) env('PROMO_WEBHOOK_TOLERANCE', 300)),
        // 编辑链接有效期（秒，帧印上限 7 天）
        'editor_ttl' => max(600, (int) env('PROMO_EDITOR_TTL', 6 * 3600)),
        'quality' => in_array(env('PROMO_RENDER_QUALITY', 'high'), ['high', 'medium', 'low'], true) ? env('PROMO_RENDER_QUALITY', 'high') : 'high',
    ],

    'callback_base' => rtrim((string) env('PROMO_CALLBACK_BASE', ''), '/'),
    'editor_return_url' => trim((string) env('PROMO_EDITOR_RETURN_URL', '')),

    'daily_limit' => max(0, (int) env('PROMO_DAILY_RENDER_LIMIT', 10)),
    'upload_mb' => max(1, (int) env('PROMO_UPLOAD_MB', 20)),
    // 全平台在途（排队 + 渲染中）上限，防止批量预生成把帧印队列塞满
    'max_inflight' => max(1, (int) env('PROMO_MAX_INFLIGHT', 200)),
    // 夜间批量预生成：每次最多提交多少条
    'batch_per_run' => max(1, (int) env('PROMO_BATCH_PER_RUN', 100)),
    // 轮询兜底：提交后多少秒还没收到回调就主动查
    'poll_after_seconds' => max(30, (int) env('PROMO_POLL_AFTER', 120)),
    // 在途超过多少小时视为失败（帧印丢任务时不至于永远「生成中」）
    'stuck_hours' => max(1, (int) env('PROMO_STUCK_HOURS', 12)),

    'storage' => in_array(env('PROMO_STORAGE', 'local'), ['local', 'oss'], true) ? (string) env('PROMO_STORAGE', 'local') : 'local',
    'local_root' => (string) env('PROMO_LOCAL_ROOT', storage_path('app/promo')),
    'oss' => [
        // 阿里云 OSS（签名 V1）。键名进 jdy2.conf，值由运维填
        'endpoint' => rtrim((string) env('PROMO_OSS_ENDPOINT', ''), '/'),   // https://oss-cn-hangzhou.aliyuncs.com
        'bucket' => (string) env('PROMO_OSS_BUCKET', ''),
        'access_key_id' => (string) env('PROMO_OSS_ACCESS_KEY_ID', ''),
        'access_key_secret' => (string) env('PROMO_OSS_ACCESS_KEY_SECRET', ''),
        'prefix' => trim((string) env('PROMO_OSS_PREFIX', 'jdy2-promo'), '/'),
    ],
    'retention_days' => max(1, (int) env('PROMO_RETENTION_DAYS', 90)),
    'download_ttl' => max(60, (int) env('PROMO_DOWNLOAD_TTL', 600)),
    'download_base' => rtrim((string) env('PROMO_DOWNLOAD_BASE', '/api/v1/partner-public/promo/files'), '/'),

    // 样例服务商（模板预览用；也可以在预览时指定一个真实服务商主体）
    'sample' => [
        'partner_name' => '示例科技服务商',
        'partner_slogan' => '让每家企业都用上好系统',
        'partner_phone' => '400-000-0000',
        'partner_contact' => '王经理',
        'partner_city' => '杭州',
        'promo_code' => 'SAMPLE00',
    ],
    // 样例 promo_url 的域名（REFERRAL_PUBLIC_BASE 未配置时用 APP_URL）
    'sample_url_base' => rtrim((string) env('REFERRAL_PUBLIC_BASE', env('APP_URL', 'https://example.com')), '/'),
];
