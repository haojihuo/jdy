<?php

/*
 * 模型路由表（方案 §8.3）。只改这里，不改代码。
 *
 * providers：厂商接入（全部 OpenAI Chat Completions 兼容口）。
 *   keys.research 给联网研究 worker，keys.pipeline 给代码流水线；缺哪把就回落到另一把。
 *   thinking 风格：
 *     deepseek  -> thinking: {type: enabled|disabled} + reasoning_effort
 *     zhipu     -> glm-5.3 系始终思考，只认 reasoning_effort（low|high|max）
 *     kimi      -> kimi-k3 只认顶层 reasoning_effort；k2.7-code 什么都不传；k2.6 用 thinking.type
 *     ark       -> thinking: {type: enabled|disabled}
 *     qwen      -> enable_thinking: bool
 *
 * models：模型能力声明，决定 payload 怎么拼。
 *   thinking: always | switchable | none      effort: 是否支持 reasoning_effort
 *   fixed_sampling: 不允许传 temperature / top_p（Kimi）
 *   preserve_reasoning: 多轮必须把 assistant 的 reasoning_content 原样回传（Kimi K3 / K2.7-code）
 *
 * stages：阶段 -> primary / reviewer / arbiter / fallback / escalate，以及默认 effort、max_tokens、thinking。
 */
return [
    'providers' => [
        'deepseek' => [
            'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
            'chat_path' => '/chat/completions',
            'keys' => ['research' => env('DEEPSEEK_API_KEY_A'), 'pipeline' => env('DEEPSEEK_API_KEY_B')],
            'thinking_style' => 'deepseek',
        ],
        'zhipu' => [
            'base_url' => env('ZHIPU_BASE_URL', 'https://open.bigmodel.cn/api/paas/v4'),
            'chat_path' => '/chat/completions',
            'keys' => ['research' => env('ZHIPU_API_KEY_A'), 'pipeline' => env('ZHIPU_API_KEY_B')],
            'thinking_style' => 'zhipu',
        ],
        'kimi' => [
            'base_url' => env('MOONSHOT_BASE_URL', 'https://api.moonshot.cn/v1'),
            'chat_path' => '/chat/completions',
            'keys' => ['research' => env('MOONSHOT_API_KEY_A'), 'pipeline' => env('MOONSHOT_API_KEY_B')],
            'thinking_style' => 'kimi',
        ],
        'ark' => [
            'base_url' => env('ARK_BASE_URL', 'https://ark.cn-beijing.volces.com/api/v3'),
            'chat_path' => '/chat/completions',
            'keys' => ['research' => env('ARK_API_KEY_A'), 'pipeline' => env('ARK_API_KEY_B')],
            'thinking_style' => 'ark',
        ],
        'qwen' => [
            'base_url' => env('DASHSCOPE_BASE_URL', 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
            'chat_path' => '/chat/completions',
            'keys' => ['research' => env('DASHSCOPE_API_KEY_A'), 'pipeline' => env('DASHSCOPE_API_KEY_B')],
            'thinking_style' => 'qwen',
        ],
    ],

    'models' => [
        'deepseek-flash' => ['provider' => 'deepseek', 'thinking' => 'switchable', 'effort' => true, 'vision' => true, 'context' => 1000000],
        'glm-5.3' => ['provider' => 'zhipu', 'thinking' => 'always', 'effort' => true, 'vision' => false, 'context' => 1000000],
        'glm-5.3-flash' => ['provider' => 'zhipu', 'thinking' => 'always', 'effort' => true, 'vision' => true, 'context' => 1000000],
        'glm-5.3-flashx' => ['provider' => 'zhipu', 'thinking' => 'always', 'effort' => true, 'vision' => true, 'context' => 1000000],
        'kimi-k3' => ['provider' => 'kimi', 'thinking' => 'always', 'effort' => true, 'vision' => true, 'context' => 1000000, 'fixed_sampling' => true, 'preserve_reasoning' => true],
        // K2 系列官方 2026 年 12 月底下线：停用，只留声明，好让老记录和已存的设置还认得出名字
        'kimi-k2.7-code' => ['provider' => 'kimi', 'thinking' => 'always', 'effort' => false, 'vision' => false, 'context' => 256000, 'fixed_sampling' => true, 'preserve_reasoning' => true, 'enabled' => false],
        'kimi-k2.7-code-highspeed' => ['provider' => 'kimi', 'thinking' => 'always', 'effort' => false, 'vision' => false, 'context' => 256000, 'fixed_sampling' => true, 'preserve_reasoning' => true, 'enabled' => false],
        'kimi-k2.6' => ['provider' => 'kimi', 'thinking' => 'switchable', 'effort' => false, 'vision' => true, 'context' => 256000, 'fixed_sampling' => true, 'enabled' => false],
        'doubao-seed-2-1-pro-260915' => ['provider' => 'ark', 'thinking' => 'switchable', 'effort' => false, 'vision' => true, 'context' => 1024000],
        'doubao-seed-2-1-lite-260915' => ['provider' => 'ark', 'thinking' => 'switchable', 'effort' => false, 'vision' => true, 'context' => 1024000, 'enabled' => false],
        'qwen3.8-max' => ['provider' => 'qwen', 'thinking' => 'switchable', 'effort' => false, 'vision' => true, 'context' => 1000000],
        'qwen3.8-flash' => ['provider' => 'qwen', 'thinking' => 'switchable', 'effort' => false, 'vision' => true, 'context' => 1000000],
    ],

    'stages' => [
        // PM 主脑：需求挖掘 agent 循环
        'pm_brain' => ['primary' => 'glm-5.3', 'reviewer' => 'kimi-k3', 'fallback' => 'qwen3.8-max', 'effort' => 'max', 'max_tokens' => 16384],
        // 研究：粗筛去重（便宜量大）
        'research_skim' => ['primary' => 'deepseek-flash', 'fallback' => 'glm-5.3-flashx', 'thinking' => false, 'max_tokens' => 4096],
        // 研究：精读抽取（长文）
        'research_read' => ['primary' => 'kimi-k3', 'fallback' => 'qwen3.8-max', 'effort' => 'high', 'max_tokens' => 16384],
        // 研究：下结论 / 研究报告
        'research_conclude' => ['primary' => 'glm-5.3', 'reviewer' => 'kimi-k3', 'fallback' => 'qwen3.8-max', 'effort' => 'max', 'max_tokens' => 32768],
        // 计划书。评测 plan 套件（2026-10-18，5 例）：kimi-k3 0.967 / qwen3.8-max 0.967 / glm-5.3 0.922（glm 丢分在 2 例多加了清单外模块）。
        // 曾按分数把主笔换成 kimi-k3，真实会话里一份 30k token 的计划书 kimi 写了 >10 分钟撞 HTTP 超时（600 s）三次被 Job 超时杀掉；
        // glm-5.3 同等篇幅 4~6 分钟。所以主笔仍 glm-5.3，「多加模块」交给 reviewer kimi-k3 盯（prompt 里明确要抓凭空捏造），仲裁 qwen3.8-max。
        'plan' => ['primary' => 'glm-5.3', 'reviewer' => 'kimi-k3', 'arbiter' => 'qwen3.8-max', 'effort' => 'max', 'max_tokens' => 32768],
        // 原型（看渲染截图自修正）
        'prototype' => ['primary' => 'glm-5.3-flash', 'fallback' => 'doubao-seed-2-1-pro-260915', 'effort' => 'high', 'max_tokens' => 32768],
        'prototype_judge' => ['primary' => 'doubao-seed-2-1-pro-260915', 'fallback' => 'qwen3.8-max', 'thinking' => true, 'max_tokens' => 4096],
        // 代码规格（计划书 + 原型规格 → 表 / 接口 / 状态机 / 单据号 / 权限映射；一次 JSON 调用，程序校验补全）
        'code_spec' => ['primary' => 'glm-5.3', 'fallback' => 'kimi-k3', 'effort' => 'high', 'max_tokens' => 32768],
        // 后端代码（每实体一次：migration / model / controller / 路由片段 / 测试）
        'backend_code' => ['primary' => 'glm-5.3', 'fallback' => 'qwen3.8-max', 'effort' => 'high', 'max_tokens' => 32768],
        // 前端代码（每页一次：原型页 @/proto/data → @/hs api 真调用，保留评审通过的结构与样式）
        'frontend_code' => ['primary' => 'glm-5.3', 'fallback' => 'qwen3.8-max', 'effort' => 'high', 'max_tokens' => 32768],
        // 自检回修：逐级升级
        'repair' => ['primary' => 'deepseek-flash', 'escalate' => ['glm-5.3'], 'thinking' => true, 'effort' => 'high', 'max_tokens' => 16384],
        // 安审
        'security_review' => ['primary' => 'glm-5.3', 'reviewer' => 'kimi-k3', 'arbiter' => 'qwen3.8-max', 'effort' => 'max', 'max_tokens' => 16384],
        // 测试用例
        'tests' => ['primary' => 'deepseek-flash', 'fallback' => 'glm-5.3', 'max_tokens' => 16384],
        // 读客户材料（图纸 / 截图 / 草图 / PDF）
        'read_material' => ['primary' => 'doubao-seed-2-1-pro-260915', 'fallback' => 'glm-5.3-flash', 'thinking' => true, 'max_tokens' => 8192],
        // 工作台小任务
        'quick' => ['primary' => 'glm-5.3-flashx', 'fallback' => 'deepseek-flash', 'effort' => 'low', 'thinking' => false, 'max_tokens' => 2048],
    ],

    // 思考 token 算在 max_tokens 里。请求里的 maxTokens 是「正文预算」，发给厂商时按档位再加这段余量
    // （2026-10-17 实测：glm-5.3-flashx 对「1+1=？」思考就用了 61 token，max_tokens=64 → content 为空）。
    'reasoning_headroom' => ['low' => 2048, 'high' => 8192, 'max' => 16384, 'default' => 4096],

    'http' => [
        'connect_timeout' => (int) env('LLM_CONNECT_TIMEOUT', 10),
        'timeout' => (int) env('LLM_TIMEOUT', 600),
        'max_attempts' => (int) env('LLM_MAX_ATTEMPTS', 3),
        'backoff_ms' => (int) env('LLM_BACKOFF_MS', 1500),
    ],
];
