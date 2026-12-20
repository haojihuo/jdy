<?php

/*
 * jdy2 审计修复（D 包）：oss-service 的 overlay 配置（新增文件，框架按文件名自动加载为 config('jdy2_oss.*')）。
 * 放成配置文件而不是在 Provider 里读 env()：这样 config:cache 之后这些键仍然有效。
 * 各项含义见 App\Providers\Jdy2OssGuardServiceProvider 的头注释；值由 apply-overlay.sh 写进 .env。
 */

return [
    // 契约 2.1：服务间口令与强制开关（开关关 = 缺口令只记日志）
    'internal_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    'internal_token_enforce' => filter_var(env('INTERNAL_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),

    // 附件地址签名（S06-10）：log = 没签名、过期的照样给，只记日志；enforce = 403。写错按 log
    'link_mode' => strtolower(trim((string) env('OSS_LINK_MODE', 'log'))) === 'enforce' ? 'enforce' : 'log',
    // 和网关、site-service 用同一个值；不写就用 OSS_RAW_TOKEN 推出来
    'link_key' => trim((string) env('JDY2_OSS_LINK_KEY', '')),
    // 本来就给所有人看的素材，不要签名（和网关 JDY2_FILE_PUBLIC_DOMAINS 一致）
    'public_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('JDY2_FILE_PUBLIC_DOMAINS', 'system-app,user-avatar,weixin-message-cover,market-product,market-asset'))))),

    // 上传扩展名白名单（逗号分隔）；留空用 Jdy2OssUploadPolicy 里的内置清单
    'upload_allowed_extensions' => array_values(array_filter(array_map(
        static fn (string $e): string => strtolower(trim($e, " \t\n\r\0\x0B.")),
        explode(',', (string) env('OSS_UPLOAD_ALLOWED_EXTENSIONS', ''))
    ))),
    // false = 白名单外的类型、扩展名与内容不符只记日志；可执行 / 可同源渲染的类型不受它影响，一律拒绝
    'upload_allowlist_enforce' => filter_var(env('OSS_UPLOAD_ALLOWLIST_ENFORCE', false), FILTER_VALIDATE_BOOL),

    // 单文件上限（KB，0 = 不另设）、企业总容量（MB，0 = 不检查）；quota_enforce=false 时超限只记日志
    'upload_max_kb' => max(0, (int) env('OSS_UPLOAD_MAX_KB', 0)),
    // 平台单文件硬上限（MB）：企业套餐再高也不超过它，要和网关、nginx 的 JDY2_UPLOAD_MAX_MB 一致
    'upload_hard_max_mb' => max(20, (int) env('JDY2_UPLOAD_MAX_MB', 1024)),
    // 分片上传（大文件）：每片大小要小于 CDN / WAF 放行的请求体（正式站实测 12MB 能过、16MB 被拦），也要让慢网络在客户端 300 秒超时内传完一片
    'chunk_part_mb' => max(1, (int) env('JDY2_CHUNK_PART_MB', 4)),
    'chunk_dir' => (string) env('JDY2_CHUNK_DIR', ''),                           // 空 = storage/app/jdy2-chunk-uploads
    'chunk_idle_minutes' => max(10, (int) env('JDY2_CHUNK_IDLE_MINUTES', 120)),  // 这么久没有新片就作废
    'chunk_max_per_user' => max(1, (int) env('JDY2_CHUNK_MAX_PER_USER', 30)),    // 每人同时在传的文件数
    'chunk_reserve_free_mb' => max(0, (int) env('JDY2_CHUNK_RESERVE_FREE_MB', 5120)), // 磁盘至少留这么多空闲
    'enterprise_quota_mb' => max(0, (int) env('OSS_ENTERPRISE_QUOTA_MB', 0)),
    'quota_enforce' => filter_var(env('OSS_QUOTA_ENFORCE', false), FILTER_VALIDATE_BOOL),
];
