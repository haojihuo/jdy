<?php

/*
 * 官网 AI 起稿与改写（S4，契约 product/28 §1 S4 行、H2、H7、H9）。只改这里，不改代码。
 *
 * 密钥只从 .env 来（部署脚本 38 从 ai-service / page-service 现有 .env 复制同名键，见 product/site-handoff/S4.md），
 * 不写进仓库、不打印。没配密钥的厂商自动跳过；一个都没有 = 直接走行业默认组合（不扣点）。
 */
return [
    // 开关 SITE_AI_ENABLED（H9，默认开）：关了 AI 接口一律 503，向导页提示「AI 起稿暂不可用」
    'enabled' => filter_var(env('SITE_AI_ENABLED', true), FILTER_VALIDATE_BOOL),

    /*
     * 路由中间件（S1-接口 §7）：site.tenant = 网关口令 + 企业 / 用户 + 管理员 + SITE_ENABLED；site.feature = f_website（只拦写）。
     * 跑完后 $request->attributes 里要有 company_id、user_id。
     */
    'middleware' => ['site.tenant'],
    'feature_middleware' => ['site.feature'],

    // 每次扣多少 AI 点（H2：起稿 30，区块改写 2；SEO 生成按改写算）。失败（含退回行业默认组合）不扣
    'points' => [
        'draft' => (float) env('SITE_AI_POINTS_DRAFT', 30),
        'rewrite' => (float) env('SITE_AI_POINTS_REWRITE', 2),
        'seo' => (float) env('SITE_AI_POINTS_SEO', 2),
    ],

    // 统一点数（product/44）：打开后直接向 billing 按动作冻结 → 做成了结算 → 没成全退（余额 0 不开工），点数按价目表；
    // 不再经 ai-service 事后记定额。要和 billing 的 BILLING_POINTS_MODE 一起开。
    'points_mode' => filter_var(env('SITE_AI_POINTS_MODE', false), FILTER_VALIDATE_BOOL),
    'points_actions' => ['draft' => 'site_draft', 'rewrite' => 'site_rewrite', 'seo' => 'site_seo'],

    // 点数记账走 ai-service（与 page-service 页面助手同一本账 ai_usage_ledger，由它统一交给 billing）
    'ai_service' => [
        'url' => rtrim((string) env('AI_SERVICE_URL', 'http://127.0.0.1:9213'), '/'),
        'token' => trim((string) env('AI_INTERNAL_TOKEN', '')),
        'timeout' => (int) env('SITE_AI_BILLING_TIMEOUT', 5),
        // 记账场景：ai-service UsageContext::SCENE_LABELS 里已有的键（AI 小工具）；ai-service 加了专用场景后改这里
        'scene' => (string) env('SITE_AI_SCENE', 'tool'),
        // 账本里显示的「模型」名（定额计费的标记，没有命中任何点数系数 = 系数 1）
        'model_label' => 'site-ai-flat',
        // ai-service 的 1 点 = 多少 token（ai-service AI_QUOTA_TOKENS_PER_POINT，默认 1000）；定额按它折成 token 报
        'tokens_per_point' => max(1, (int) env('AI_QUOTA_TOKENS_PER_POINT', 1000)),
        // 开工前查额度（GET /internal/usage）：额度不够回 402 QUOTA_EXCEEDED；问不到放行
        'enforce' => filter_var(env('SITE_AI_QUOTA_ENFORCE', true), FILTER_VALIDATE_BOOL),
    ],

    /*
     * 模型链：先试第一个，不行按顺序换（与 ai-service AI_MODELS_PRIMARY=deepseek 一致，主力用不带思考的快模型）。
     * 都是 OpenAI Chat Completions 兼容口。
     */
    'providers' => [
        'deepseek' => [
            'base_url' => rtrim((string) env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'), '/'),
            'key' => trim((string) env('DEEPSEEK_API_KEY', '')),
            'style' => 'deepseek',
        ],
        'kimi' => [
            'base_url' => rtrim((string) (env('MOONSHOT_BASE_URL') ?: env('KIMI_BASE_URL') ?: 'https://api.moonshot.cn/v1'), '/'),
            'key' => trim((string) (env('MOONSHOT_API_KEY') ?: env('KIMI_API_KEY', ''))),
            'style' => 'kimi',
        ],
        'qwen' => [
            'base_url' => rtrim((string) env('DASHSCOPE_BASE_URL', 'https://dashscope.aliyuncs.com/compatible-mode/v1'), '/'),
            'key' => trim((string) env('DASHSCOPE_API_KEY', '')),
            'style' => 'qwen',
        ],
        'zhipu' => [
            'base_url' => rtrim((string) env('ZHIPU_BASE_URL', 'https://open.bigmodel.cn/api/paas/v4'), '/'),
            'key' => trim((string) env('ZHIPU_API_KEY', '')),
            'style' => 'zhipu',
        ],
    ],
    'models' => [
        'deepseek-chat' => ['provider' => 'deepseek', 'max_tokens' => 8192],
        'kimi-k3.1-pro' => ['provider' => 'kimi', 'max_tokens' => 16384, 'effort' => 'low'],
        'qwen4-max' => ['provider' => 'qwen', 'max_tokens' => 16384, 'effort' => 'low'],
        'glm-4.6' => ['provider' => 'zhipu', 'max_tokens' => 16384],
    ],
    'chain' => array_values(array_filter(array_map('trim', explode(',', (string) env('SITE_AI_MODELS', 'deepseek-chat,kimi-k3.1-pro,glm-4.6'))))),
    'http' => [
        'connect_timeout' => (int) env('SITE_AI_CONNECT_TIMEOUT', 10),
        // 起稿一次大调用；改写、SEO 小调用
        'draft_timeout' => (int) env('SITE_AI_DRAFT_TIMEOUT', 180),
        'small_timeout' => (int) env('SITE_AI_SMALL_TIMEOUT', 60),
    ],

    // 起稿：后台跑（响应先回 draft_id，前端轮询进度）。false = 同步跑完再回（测试 / 排障用）
    'async' => filter_var(env('SITE_AI_ASYNC', true), FILTER_VALIDATE_BOOL),
    // 起稿结果在缓存里留多久（秒）：选定方案、换一批都在这段时间里
    'draft_ttl' => (int) env('SITE_AI_DRAFT_TTL', 7200),
    // 一家企业同时只跑一个起稿；锁多久自动放（秒）
    'draft_lock' => 300,

    // 频率（每家企业每分钟）
    'rate' => [
        'draft_per_minute' => (int) env('SITE_AI_DRAFT_RATE', 3),
        'small_per_minute' => (int) env('SITE_AI_SMALL_RATE', 30),
    ],

    // 参考网址抓取（防 SSRF：只公网 http(s)、禁内网 / 回环 / 元数据地址、跳转逐跳复查、超时 8 秒、≤2MB）
    'reference' => [
        'enabled' => filter_var(env('SITE_AI_REFERENCE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'timeout' => 8,
        'max_bytes' => 2 * 1024 * 1024,
        'max_redirects' => 3,
        'ports' => [80, 443],
        'user_agent' => 'Mozilla/5.0 (compatible; jdy2-site-ai/1.0; structure-only)',
    ],

    // 校验器：S1 交付后填它的类名（要有 validate(array $config): array 方法，回错误列表）；空 = 用 S4 自带的最小校验器
    'validator' => (string) env('SITE_AI_VALIDATOR', ''),

    // 起稿的三套方案换成「模板」里的样子（契约 74）；false = 还用旧的三个主题
    'templates' => (bool) env('SITE_AI_TEMPLATES', true),

    // 主题（H3）。S1 / S2 的主题目录在时以目录为准（resources/themes/<key>/theme.json）
    'themes' => [
        'steady-blue' => ['name' => '稳重蓝', 'primary' => '#1F5FBF', 'accent' => '#F29B30'],
        'tech-dark' => ['name' => '科技深色', 'primary' => '#00B4D8', 'accent' => '#36E2A0'],
        'clean-white' => ['name' => '简约白', 'primary' => '#222222', 'accent' => '#C8102E'],
    ],
];
