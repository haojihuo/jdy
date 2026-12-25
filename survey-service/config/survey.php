<?php

/*
 * 问卷微服务配置，全部来自 .env：
 *   SURVEY_PUBLIC_BASE               手机填写页公网基址（不带尾斜杠），短链 = base/<code>
 *   SURVEY_MAX_FILE_MB               填写端附件单文件上限
 *   SURVEY_MAX_FILES_PER_QUESTION    单题最多附件数
 *   SURVEY_PUBLIC_RATE_PER_MINUTE    公开接口每 IP 每分钟请求上限
 *   COMPANY_SERVICE_URL              平台 company-service（只读：问成员等级）
 *   PLATFORM_CACHE_TTL               成员等级缓存秒数
 *   GATEWAY_INTERNAL_TOKEN           网关 → 本服务的内部口令（审计 Z-090），11-survey-service.sh 从 jdy2.conf 写入
 *   GATEWAY_TOKEN_ENFORCE            false（默认）= 缺口令 / 口令不对只记日志；true = 拒绝。等网关侧带上口令后再开
 *   SURVEY_EXAM_REQUIRE_ATTEMPT      限时考试交卷必须带服务端签发的开考令牌（审计 Z-054），默认 true
 *   SURVEY_UPLOAD_RATE_PER_MINUTE    填写端上传每 IP 每问卷每分钟次数（审计 Z-099）
 *   SURVEY_MAX_STORAGE_MB_PER_SURVEY / SURVEY_MAX_STORAGE_MB_PER_COMPANY   填写端附件容量上限（MB，0 = 不限）
 *   SURVEY_ORPHAN_FILE_HOURS         上传后多久没随答卷提交就清理
 */
return [
    'public_base' => rtrim((string) env('SURVEY_PUBLIC_BASE', 'http://127.0.0.1:5174/s'), '/'),
    'max_file_mb' => max(1, (int) env('SURVEY_MAX_FILE_MB', 10)),
    'max_files_per_question' => max(1, (int) env('SURVEY_MAX_FILES_PER_QUESTION', 5)),
    'public_rate_per_minute' => max(1, (int) env('SURVEY_PUBLIC_RATE_PER_MINUTE', 60)),
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'platform_cache_ttl' => max(1, (int) env('PLATFORM_CACHE_TTL', 60)),
    'gateway_token' => (string) env('GATEWAY_INTERNAL_TOKEN', ''),
    // 平台服务之间的公共内部口令：调 company-service 时带 X-Internal-Service-Token（修复计划 2.1）；为空则不带
    'internal_service_token' => (string) env('INTERNAL_SERVICE_TOKEN', ''),
    'gateway_token_enforce' => filter_var(env('GATEWAY_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),
    // 考试：限时考试交卷是否必须带开考令牌；「超时交卷」比时限最多早到多少秒仍认（两端时钟 / 网络误差）；
    // 超过时限多少秒之后交的卷一律记为超时（仍然收卷，用时照实记）
    'exam_require_attempt' => filter_var(env('SURVEY_EXAM_REQUIRE_ATTEMPT', true), FILTER_VALIDATE_BOOL),
    'exam_timeout_tolerance_sec' => 15,
    'exam_grace_sec' => 120,
    'upload_rate_per_minute' => max(1, (int) env('SURVEY_UPLOAD_RATE_PER_MINUTE', 10)),
    'max_storage_mb_per_survey' => max(0, (int) env('SURVEY_MAX_STORAGE_MB_PER_SURVEY', 1024)),
    'max_storage_mb_per_company' => max(0, (int) env('SURVEY_MAX_STORAGE_MB_PER_COMPANY', 10240)),
    'orphan_file_hours' => max(1, (int) env('SURVEY_ORPHAN_FILE_HOURS', 24)),
    // 平台后台 X5：平台企业号（PLATFORM_COMPANY_ID，多个用 SURVEY_PLATFORM_COMPANY_IDS 逗号隔开，缺省 1）。
    // 只有平台企业的超管 / 管理员能进 /survey/admin/*（网关 Jdy2PlatformRouteGuard 先按 platform_admin 拦一道）
    'platform_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) (env('SURVEY_PLATFORM_COMPANY_IDS') ?: env('PLATFORM_COMPANY_ID', '1')))), fn (int $id): bool => $id > 0)),
    'disk' => 'local',
    // 问卷导入导出（契约 product/68）。关掉导入 = 导入、撤销、题目导出都不可用；关掉 export_v2 = 答卷导出只剩「方便看」单表
    'import_enabled' => filter_var(env('SURVEY_IMPORT_ENABLED', true), FILTER_VALIDATE_BOOL),
    'export_v2_enabled' => filter_var(env('SURVEY_EXPORT_V2_ENABLED', true), FILTER_VALIDATE_BOOL),
    // 平台网页地址，附件链接用；不配就用 public_base 的主机
    'console_base' => rtrim((string) env('SURVEY_CONSOLE_BASE', ''), '/'),
    'max_questions' => 200,
    'max_options' => 100,
    'code_length' => 6,
];
