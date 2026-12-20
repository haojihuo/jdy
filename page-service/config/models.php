<?php

/*
 * 页面助手用的模型（docs/page-research/01-模型与截图探查.md §5.4、§7、§8.2）。只改这里，不改代码。
 *
 * providers：厂商接入，都是 OpenAI Chat Completions 兼容口。style 决定请求参数怎么拼（App\Llm\PayloadShaper）：
 *     kimi   max_completion_tokens、顶层 reasoning_effort（low | high | max）、stream_options.include_usage
 *     qwen   max_tokens、enable_thinking、preserve_thinking、reasoning_effort（low | high | xhigh）、stream_options.include_usage
 *     zhipu  max_tokens（带工具时封顶 16,384）、thinking{type: enabled, clear_thinking: false}、reasoning_effort、带工具时 tool_stream
 *   密钥只从 .env 来（安装脚本在服务器上写进去），不写进仓库。
 * chain：先试第一个，不行了按顺序往后换（切换规则在 App\Llm\ModelGateway）。没配密钥的自动跳过。
 */
return [
    'providers' => [
        'kimi' => [
            'label' => 'Kimi',
            // 契约 17 · A1/A3：认 ai-service 的键名 KIMI_API_KEY / KIMI_BASE_URL 作别名。
            // AIK 集成：线上密钥一直在 MOONSHOT_API_KEY（部署脚本 22 写的），所以 MOONSHOT_* 有值时以它为准，
            // KIMI_* 只在 MOONSHOT_* 为空时兜底——别名不能把现有密钥盖掉。
            'base_url' => rtrim((string) (env('MOONSHOT_BASE_URL') ?: env('KIMI_BASE_URL') ?: 'https://api.moonshot.cn/v1'), '/'),
            'key' => trim((string) (env('MOONSHOT_API_KEY') ?: env('KIMI_API_KEY', ''))),
            'style' => 'kimi',
        ],
        'qwen' => [
            'label' => '千问',
            'base_url' => rtrim((string) env('DASHSCOPE_BASE_URL', 'https://dashscope.aliyuncs.com/compatible-mode/v1'), '/'),
            'key' => trim((string) env('DASHSCOPE_API_KEY', '')),
            'style' => 'qwen',
        ],
        'zhipu' => [
            'label' => '智谱',
            'base_url' => rtrim((string) env('ZHIPU_BASE_URL', 'https://open.bigmodel.cn/api/paas/v4'), '/'),
            'key' => trim((string) env('ZHIPU_API_KEY', '')),
            'style' => 'zhipu',
        ],
    ],

    'models' => [
        // 主力。思考力度固定 high：max 慢四成看不出更好，low 看图会漏；一个任务里不改力度（会让缓存失效）
        'kimi-k3.1-pro' => ['provider' => 'kimi', 'effort' => 'high', 'max_tokens' => 32768, 'vision' => true],
        // 加速版：价格两倍、快两三倍。没用它从头跑完过一个任务，默认不在 chain 里
        'kimi-k3.1-pro-highspeed' => ['provider' => 'kimi', 'effort' => 'high', 'max_tokens' => 32768, 'vision' => true],
        // 备用
        'qwen4-max' => ['provider' => 'qwen', 'effort' => 'high', 'max_tokens' => 32768, 'vision' => true],
        // 第二备用（三次里有一次原地打转，所以排最后）
        'glm-5.4' => ['provider' => 'zhipu', 'effort' => 'high', 'max_tokens' => 32768, 'vision' => true],
    ],

    // AI_MODELS_PAGE（契约 17 统一键名）优先，其次旧键 PAGE_AI_MODELS
    'chain' => array_values(array_filter(array_map('trim', explode(',', (string) (env('AI_MODELS_PAGE') ?: env('PAGE_AI_MODELS', 'kimi-k3.1-pro,qwen4-max,glm-5.4')))))),

    /*
     * 手动切换（契约 17 · A1）：钉在 chain 里的某个型号上，新任务从它开始（它不行了照样往后换）。空 = 自动（主力 + 熔断）。
     * 平台管理员在 ai-service「AI 模型主备」页切的是 ai-service 自己的；页面服务改这里（.env AI_MODELS_PAGE_PIN）后重载 fpm 生效。
     */
    'pin' => trim((string) env('AI_MODELS_PAGE_PIN', '')),

    'http' => [
        'connect_timeout' => (int) env('PAGE_AI_CONNECT_TIMEOUT', 10),
        // 等第一块数据、两块之间空转、单次请求总时长（秒）
        'first_chunk_timeout' => (int) env('PAGE_AI_FIRST_CHUNK_TIMEOUT', 60),
        'idle_timeout' => (int) env('PAGE_AI_IDLE_TIMEOUT', 60),
        'total_timeout' => (int) env('PAGE_AI_TOTAL_TIMEOUT', 600),
    ],

    'retry' => [
        // 过载、5xx、连不上、流断了：同一家再试，间隔（秒）；试完还不行切备用
        'delays' => [2, 6],
        // 被限流：照 Retry-After 等，没有就等这么久；最多等多久
        'rate_limit_wait' => 10,
        'rate_limit_max_wait' => 30,
    ],

    // 主力在 window 秒里失败 failures 次，就歇 rest 秒：这期间新任务直接用备用
    'breaker' => [
        'failures' => (int) env('AI_MODELS_BREAKER_FAILURES', 3),
        'window' => (int) env('AI_MODELS_BREAKER_WINDOW', 300),
        'rest' => (int) env('AI_MODELS_PAGE_BREAKER_REST', 600),
    ],
];
