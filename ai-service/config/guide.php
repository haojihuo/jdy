<?php

/*
 * 平台教程问答（product/guide）。只给平台管理员用：路由在 platform-content/guide/* 下，网关守卫 + PlatformAdminGate 双重判定。
 * 回答用的模型见 config/ai_models.php 的 purposes.guide；这里只有检索与限额。
 */
return [
    'kb_path' => resource_path('guide/kb'),
    'img_path' => resource_path('guide/img'),
    'daily_turns' => (int) env('AI_GUIDE_DAILY_TURNS', 200),
    // 思考档位：low / high / max
    'effort' => (string) env('AI_GUIDE_EFFORT', 'low'),
    'max_tokens' => (int) env('AI_GUIDE_MAX_TOKENS', 8192),
    'max_rounds' => 5,
    'time_limit' => 120,
    // 资料目录：focused = 只列检索命中的模块（R3 降本，默认）；full = 全部 600 多条（约多 1.3 万 token）
    'catalog' => (string) env('AI_GUIDE_CATALOG', 'focused'),
    // 先给模型看的条数；之后它可以自己再查
    'first_hits' => 8,
    // 需求分析：查得更多、写得更长
    'analysis' => [
        'effort' => (string) env('AI_GUIDE_ANALYSIS_EFFORT', 'low'),
        'max_tokens' => (int) env('AI_GUIDE_ANALYSIS_MAX_TOKENS', 16384),
        'max_rounds' => 5,
        'time_limit' => 200,
        'first_hits' => 18,
    ],
    'embedding' => [
        // 用智谱的 OpenAI 兼容 embedding；没配密钥或接口失败时自动只用关键词检索
        'enabled' => filter_var(env('AI_GUIDE_EMBEDDING', true), FILTER_VALIDATE_BOOL),
        'model' => (string) env('AI_GUIDE_EMBEDDING_MODEL', 'embedding-3'),
        'dimensions' => 512,
        'batch' => 32,
        'timeout' => 15,
    ],
    // 平台 AI 配置助手（product/34）：关着时只有教程问答，卡片接口回 503 GUIDE_CONFIG_DISABLED
    'config' => [
        'enabled' => filter_var(env('AI_GUIDE_CONFIG_ENABLED', false), FILTER_VALIDATE_BOOL),
        // 用当前登录人的令牌回调网关上现有的后台接口
        'gateway_url' => rtrim((string) env('AI_GUIDE_GATEWAY_URL', ''), '/'),
        'timeout' => (int) env('AI_GUIDE_CONFIG_TIMEOUT', 20),
        'card_ttl_minutes' => (int) env('AI_GUIDE_CARD_TTL_MINUTES', 30),
        'review_ttl_days' => (int) env('AI_GUIDE_REVIEW_TTL_DAYS', 7),
        'attach_wait_seconds' => (int) env('AI_GUIDE_ATTACH_WAIT_SECONDS', 60),
        // 一份附件每张表最多读出多少行、整份最多多少字；超出的按「还有 N 行没读」告诉用户
        'attach_max_rows' => (int) env('AI_GUIDE_ATTACH_MAX_ROWS', 5000),
        'attach_max_chars' => (int) env('AI_GUIDE_ATTACH_MAX_CHARS', 500000),
        // 一轮最多给模型看多少字的附件内容（分批读，合计）
        'attach_turn_chars' => (int) env('AI_GUIDE_ATTACH_TURN_CHARS', 200000),
        // 传了没发出的附件留多久；发出的按 AI_ATTACH_RETENTION_DAYS。ai:attachments-prune 每天清
        'attach_unsent_hours' => (int) env('AI_GUIDE_ATTACH_UNSENT_HOURS', 24),
        'max_rounds' => 8,
        'time_limit' => 150,
    ],
    'image_max_kb' => 800,
    'video_max_kb' => 4096,
    // 评测（ai:guide-eval）的裁判：要和答题模型不是一家
    'judge_model' => (string) env('AI_GUIDE_JUDGE_MODEL', 'glm-5.2'),
];
