<?php

/*
 * 页面助手（AI 生成页面）的设置。数值的来历见 docs/page-research/01-模型与截图探查.md §7。
 *   PAGE_AI_COMPANIES      哪些企业能用，逗号隔开的企业号；空 = 谁都不能用（先只给我们交付用）
 *   AI_SERVICE_URL         平台 ai-service（记点数、查额度、查外部 AI 授权）
 *   AI_INTERNAL_TOKEN      ai-service 的内部口令（和写死系统、网关用的是同一个）；空 = 不记点数、不查额度
 */
return [
    // 谁能用
    'companies' => array_values(array_filter(array_map('intval', explode(',', (string) env('PAGE_AI_COMPANIES', ''))), fn (int $id): bool => $id > 0)),

    // 一轮任务的上限
    'max_rounds' => (int) env('PAGE_AI_MAX_ROUNDS', 30),
    'max_work_seconds' => (int) env('PAGE_AI_MAX_WORK_SECONDS', 1200),
    'max_input_tokens' => (int) env('PAGE_AI_MAX_INPUT_TOKENS', 500000),
    'max_output_tokens' => (int) env('PAGE_AI_MAX_OUTPUT_TOKENS', 80000),
    'max_screenshots' => (int) env('PAGE_AI_MAX_SCREENSHOTS', 2),
    // 同一个文件整体重写：第几次起提醒、第几次停下交给人
    'rewrite_warn_at' => 3,
    'rewrite_stop_at' => 5,
    // 用户一句话、页面源码的长度上限（按字数，不按行数）
    'max_message_chars' => 4000,
    'max_source_chars' => (int) env('PAGE_AI_MAX_SOURCE_CHARS', 40000),
    // 一条工具结果最长多少字（再长截断，告诉模型被截了）
    'max_tool_result_chars' => 12000,
    // 看样例数据：最多几行、一个值最长多少字
    'sample_rows' => 5,
    'sample_value_chars' => 120,
    // 一轮里最多连着几次「只说话不调工具」就当它说完了
    'max_questions_per_run' => 12,

    // 后台进程
    'worker' => [
        // 多久没报平安就算进程没了（秒）；一轮任务最多被接手几次
        'lost_after' => (int) env('PAGE_AI_LOST_AFTER', 180),
        'max_attempts' => 2,
        // 没活的时候多久看一次（毫秒）
        'poll_ms' => 1000,
    ],

    // 截图
    'shots' => [
        // off 不截 / socket 服务器上（连 systemd 按连接拉起的截图单元，断网容器）/ process 本机直接起 node（要装了浏览器）
        'driver' => (string) env('PAGE_SHOT_DRIVER', 'off'),
        'socket' => (string) env('PAGE_SHOT_SOCKET', '/run/jdy2-page-shoot/shoot.sock'),
        'dir' => (string) env('PAGE_SHOT_DIR', storage_path('app/shots')),
        'jobs_dir' => (string) env('PAGE_SHOT_JOBS_DIR', storage_path('app/shot-jobs')),
        'width' => 1440,
        'height' => 900,
        'timeout' => 150,
        // 一个页面留最近几张
        'keep' => 20,
        // 截图前每个数据源取多少行喂进去
        'rows' => 50,
    ],

    // 记点数、查额度、查外部 AI 授权
    'ai_service_url' => rtrim((string) env('AI_SERVICE_URL', 'http://127.0.0.1:9213'), '/'),
    'ai_internal_token' => trim((string) env('AI_INTERNAL_TOKEN', '')),
    // ai-service →「按需求书生成页面」内部接口（/api/v1/page-internal/*）的专用口令（XA · RA P2-11）：只认这一把，
    // 不再认 AI_INTERNAL_TOKEN（那把网关、写死系统的 .env 里也有）。08 / 22 生成并写两边。没配 = 内部接口一律 403
    'page_internal_ai_token' => trim((string) env('PAGE_INTERNAL_AI_TOKEN', '')),
    'billing' => [
        'enabled' => filter_var(env('PAGE_AI_BILLING', true), FILTER_VALIDATE_BOOL),
        'enforce' => filter_var(env('PAGE_AI_QUOTA_ENFORCE', true), FILTER_VALIDATE_BOOL),
        // 开工前至少要剩多少点
        'min_points' => (float) env('PAGE_AI_MIN_POINTS', 20),
        'scene' => 'custom_page',
        'timeout' => 5,
    ],
    // 企业的「外部 AI 授权」问不到的时候按没授权算
    'consent_cache_seconds' => 30,

    'sdk_doc' => base_path('docs/sdk.md'),
    'prompt_dir' => resource_path('assistant'),
];
