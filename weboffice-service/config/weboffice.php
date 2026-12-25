<?php

/*
 * WPS WebOffice 开放平台（solution.wps.cn）接入配置。
 *
 * 全部来自 .env：
 *   WPS_APP_ID / WPS_APP_SECRET      控制台「应用管理」里的应用 ID / 应用密钥（密钥只放服务端）
 *   WPS_ENDPOINT                      WebOffice 集群地址，默认 https://o.wpsgo.com（SDK 默认值一致）
 *   WPS_SIGNATURE_ENABLED             回调签名校验开关（排障时可关，生产必须开）
 *   WPS_SIGNATURE_SKEW_SECONDS        允许的 Date 时钟偏差，0 = 不校验时间
 *   WEBOFFICE_PUBLIC_BASE             外网能访问到本服务的基址（WPS 集群要来拉文件、推保存），
 *                                     例如 https://<公网域名>/wps（由前端 nginx 直通到本服务）
 *   WEBOFFICE_TOKEN_TTL               签给前端的文档 token 有效期（秒）
 *   WEBOFFICE_LINK_TTL                给 WPS 的下载 / 上传直链有效期（秒）
 *   WEBOFFICE_MAX_FILE_MB             单个文档大小上限
 *   WEBOFFICE_FETCH_ALLOW_HOSTS       允许服务端拉取的来源（逗号分隔，host 或 host:port；不写端口只放行 80 / 443）。
 *                                     解析到内网或本机的一律拒绝；相对路径只认 /storage/、/api/v1/oss/，走网关
 *   GATEWAY_URL                       本机网关（拉取 /storage/... 这类相对地址用）
 *   GATEWAY_INTERNAL_TOKEN            网关调本服务时带的内部口令（X-Gateway-Internal-Token），与网关 .env 同值
 *   GATEWAY_TOKEN_ENFORCE             false（默认）= 口令不对只记日志；true = 拒绝。等网关带上口令后再打开
 *   WEBOFFICE_ACCESS_MODE             log（默认）= 只记日志，行为和以前一样；enforce = 只有创建人、企业超管和被授权的人能看能改（等电脑端「分享」按钮上线、用户同意后再开）
 *   WEBOFFICE_EDIT_POLICY             只在 ACCESS_MODE=log 时有用。company（默认）= 同企业成员都可编辑；creator = 只有创建者和管理员可编辑
 *   WEBOFFICE_READONLY_EXPORT         只读 token 是否允许下载 / 复制 / 打印，默认 false
 *   WPS_REQUIRE_APP_ID_HEADER         回调必须带 X-App-Id，默认 true
 *   WPS_REPLAY_GUARD                  回调重放去重：write（默认，只管带 Body 的写请求）/ all / off
 *   WEBOFFICE_RATE_READ_PER_MINUTE    业务读接口每用户每分钟上限
 *   WEBOFFICE_RATE_WRITE_PER_MINUTE   登记 / 签 token 每用户每分钟上限
 *   WEBOFFICE_MAX_UNZIP_MB            docx 解压后总大小上限
 *   WEBOFFICE_PURGE_TOKEN_DAYS        过期 token 保留天数（weboffice:purge 用）
 */
return [
    'app_id' => (string) env('WPS_APP_ID', ''),
    'app_secret' => (string) env('WPS_APP_SECRET', ''),
    'endpoint' => rtrim((string) env('WPS_ENDPOINT', 'https://o.wpsgo.com'), '/'),

    'signature_enabled' => filter_var(env('WPS_SIGNATURE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'signature_skew' => (int) env('WPS_SIGNATURE_SKEW_SECONDS', 900),

    'public_base' => rtrim((string) env('WEBOFFICE_PUBLIC_BASE', ''), '/'),
    'token_ttl' => (int) env('WEBOFFICE_TOKEN_TTL', 7200),
    'link_ttl' => (int) env('WEBOFFICE_LINK_TTL', 1800),
    'max_file_mb' => (int) env('WEBOFFICE_MAX_FILE_MB', 50),

    'fetch_allow_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('WEBOFFICE_FETCH_ALLOW_HOSTS', ''))))),
    'gateway_url' => rtrim((string) env('GATEWAY_URL', 'http://127.0.0.1:8081'), '/'),

    'gateway_token' => (string) env('GATEWAY_INTERNAL_TOKEN', ''),
    'gateway_token_enforce' => filter_var(env('GATEWAY_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),

    'access_mode' => strtolower(trim((string) env('WEBOFFICE_ACCESS_MODE', 'log'))) === 'enforce' ? 'enforce' : 'log',
    'edit_policy' => (string) env('WEBOFFICE_EDIT_POLICY', 'company'),
    'readonly_export' => filter_var(env('WEBOFFICE_READONLY_EXPORT', false), FILTER_VALIDATE_BOOL),

    'require_app_id_header' => filter_var(env('WPS_REQUIRE_APP_ID_HEADER', true), FILTER_VALIDATE_BOOL),
    'replay_guard' => (string) env('WPS_REPLAY_GUARD', 'write'),

    'rate_read_per_minute' => (int) env('WEBOFFICE_RATE_READ_PER_MINUTE', 240),
    'rate_write_per_minute' => (int) env('WEBOFFICE_RATE_WRITE_PER_MINUTE', 60),
    'max_unzip_mb' => (int) env('WEBOFFICE_MAX_UNZIP_MB', 200),
    'purge_token_days' => (int) env('WEBOFFICE_PURGE_TOKEN_DAYS', 7),

    'disk' => 'local',
];
