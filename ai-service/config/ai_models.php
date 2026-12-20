<?php

/*
 * 模型层：按「用途」路由的主备模型（契约 17 · A1–A5，AG1）。代码在 App\Infrastructure\Llm。
 *
 * 用途（purpose）：
 *   chat    生成主链路（澄清、目录、字段、产物、对话、演示数据、专家路由、知识提炼、附件 / 调研笔记的整理）
 *   fast    轻量判断（要不要联网、意图分流这类小调用）
 *   vision  看图（studio 上传的图片）
 *   file    文档解析（Kimi /v1/files purpose=file-extract；没有 Kimi 时退回本地抽取，见 Domain\Attachments\LocalExtractor）
 *   search  联网搜索（Kimi /v1/tools/search；没有 Kimi 时不搜，并在回合里说明）
 *   agent   AI 问数 Agent（思考 + 工具调用，默认只用原来的客户端，未验证 Kimi 前不要改）
 *   guide   平台教程问答（思考 + 工具调用，只给平台管理员用；准确优先，默认用更强的型号）
 *
 * 每个用途一串端点，逗号分隔，排在前面的是主模型，后面是备模型，写法：
 *   legacy               原来的 DeepSeekClient（AI_PROVIDER=deepseek|zhipu 决定是哪家；测试里的假客户端也走这里）
 *   kimi:<模型名>         Moonshot 开放平台（OpenAI 兼容）
 *   deepseek:<模型名>     DeepSeek（DEEPSEEK_API_KEY）
 *   zhipu:<模型名>        智谱（ZHIPU_API_KEY）
 * 没配密钥的端点自动跳过：KIMI_API_KEY 空着 = 各用途只剩 legacy（看图只剩智谱），行为与接入前完全一致。
 *
 * 只写键名，不写任何密钥值；部署脚本从 jdy2.conf 的 JDY2_AI_KIMI_API_KEY 写进 .env 的 KIMI_API_KEY。
 */

$list = static fn (string $raw): array => array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $s): bool => $s !== ''));

$kimiChat = (string) (env('KIMI_CHAT_MODEL') ?: 'kimi-k3.1-pro');
$kimiFast = (string) (env('KIMI_FAST_MODEL') ?: $kimiChat);
$kimiVision = (string) (env('KIMI_VISION_MODEL') ?: 'kimi-k3.1-pro');
$zhipuVision = (string) (env('ZHIPU_VISION_MODEL') ?: (env('AI_TOOL_VISION_MODEL') ?: 'glm-4.6v'));
/*
 * 首次部署安全阀（XA · RA P1-2）：chat / fast / vision 的缺省主模型。
 *   deepseek（缺省）= 原来的客户端（legacy）主、Kimi 备；看图智谱主、Kimi 备。Kimi 还没用真实密钥调通过，先当备用。
 *   kimi            = Kimi 主、原客户端 / 智谱备（平台「AI 模型主备」页探测 Kimi 通过后再切：
 *                     jdy2.conf 写 JDY2_AI_PRIMARY=kimi 重跑 08，或者在页面上把用途「固定用 Kimi」）。
 * 08-ai-service.sh 按 jdy2.conf 的 JDY2_AI_PRIMARY 写 .env 的 AI_MODELS_PRIMARY。AI_MODELS_CHAT 等显式写了的以显式为准。
 */
$primary = strtolower(trim((string) env('AI_MODELS_PRIMARY', 'deepseek'))) === 'kimi' ? 'kimi' : 'deepseek';
$pair = static fn (string $kimi, string $other): string => $primary === 'kimi' ? "{$kimi},{$other}" : "{$other},{$kimi}";

return [

    'providers' => [
        'kimi' => [
            'label' => 'Kimi',
            'api_key' => trim((string) env('KIMI_API_KEY', '')),
            // 官方地址 https://api.moonshot.cn/v1（文档站已迁到 platform.kimi.com，API 域名未变）
            'base_url' => rtrim((string) env('KIMI_BASE_URL', 'https://api.moonshot.cn/v1'), '/'),
            'api_prefix' => '',
            // 思考力度：kimi-k3.x 是常开思考的型号，生成链路量大，日常档用 low，reasoner 档用 high；留空 = 不传
            'effort' => (string) env('KIMI_REASONING_EFFORT', 'low'),
            'reasoner_effort' => (string) env('KIMI_REASONER_EFFORT', 'high'),
            'reasoner_model' => (string) (env('KIMI_REASONER_MODEL') ?: $kimiChat),
            // response_format=json_object；万一某个型号不认，把它关掉，提示词里本来就要求只输出 JSON
            'json_mode' => filter_var(env('KIMI_JSON_MODE', true), FILTER_VALIDATE_BOOL),
            // kimi-k3.x 不让传 temperature（page-service 探查结论），默认不传
            'allow_temperature' => filter_var(env('KIMI_ALLOW_TEMPERATURE', false), FILTER_VALIDATE_BOOL),
            // 传输层重试次数：比 DeepSeek 少一次，失败了尽快切备用
            'max_attempts' => (int) env('KIMI_MAX_ATTEMPTS', 2),
            'timeout' => (int) env('KIMI_TIMEOUT', (int) env('DEEPSEEK_TIMEOUT', 120)),
            'fields_concurrency' => (int) env('KIMI_CONCURRENCY', (int) env('AI_FIELDS_CONCURRENCY', 6)),
        ],
        'deepseek' => [
            'label' => 'DeepSeek',
            'api_key' => trim((string) env('DEEPSEEK_API_KEY', '')),
            'base_url' => rtrim((string) env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'), '/'),
            'api_prefix' => 'v1',
            'reasoner_model' => (string) env('DEEPSEEK_REASONER_MODEL', 'deepseek-reasoner'),
        ],
        'zhipu' => [
            'label' => '智谱',
            'api_key' => trim((string) env('ZHIPU_API_KEY', '')),
            'base_url' => rtrim((string) env('ZHIPU_BASE_URL', 'https://open.bigmodel.cn/api/paas/v4'), '/'),
            'api_prefix' => '',
        ],
    ],

    // 当前的缺省主模型（deepseek / kimi），状态页显示用
    'primary' => $primary,

    'purposes' => [
        'chat' => $list((string) (env('AI_MODELS_CHAT') ?: $pair("kimi:{$kimiChat}", 'legacy'))),
        'fast' => $list((string) (env('AI_MODELS_FAST') ?: $pair("kimi:{$kimiFast}", 'legacy'))),
        'vision' => $list((string) (env('AI_MODELS_VISION') ?: $pair("kimi:{$kimiVision}", "zhipu:{$zhipuVision}"))),
        'file' => $list((string) (env('AI_MODELS_FILE') ?: "kimi:{$kimiChat}")),
        'search' => $list((string) (env('AI_MODELS_SEARCH') ?: "kimi:{$kimiChat}")),
        'agent' => $list((string) (env('AI_MODELS_AGENT') ?: 'legacy')),
        'guide' => $list((string) (env('AI_MODELS_GUIDE') ?: 'deepseek:deepseek-v4-pro,zhipu:glm-5.2,legacy')),
    ],

    /*
     * 工作台对话框里给用户选的模型（契约 30 · 2.3）。对外只出现 key / label / hint，端点名、地址、密钥名都不下发。
     *   provider 与原来的客户端（AI_PROVIDER）是同一家时直接用 legacy，否则用 endpoint；没配密钥的自动不出现。
     *   AI_STUDIO_MODELS：允许出现哪几个 key，逗号分隔；写 none = 只留「自动」。
     */
    'studio' => [
        'enabled' => $list((string) (env('AI_STUDIO_MODELS') ?: 'deepseek,kimi,glm')),
        'models' => [
            'deepseek' => ['label' => 'DeepSeek', 'hint' => '反应快，日常搭建够用', 'provider' => 'deepseek', 'endpoint' => 'deepseek:'.(string) (env('DEEPSEEK_MODEL') ?: 'deepseek-chat')],
            'kimi' => ['label' => 'Kimi', 'hint' => '擅长读长资料，消耗的点数更多', 'provider' => 'kimi', 'endpoint' => "kimi:{$kimiChat}"],
            'glm' => ['label' => '智谱 GLM', 'hint' => '中文表达稳，可作备选', 'provider' => 'zhipu', 'endpoint' => 'zhipu:'.(string) (env('ZHIPU_MODEL') ?: 'glm-4.6')],
        ],
        // 平台开关：工作台里要不要出现 AI 小工具（关了之后入口、建议、提示词里都不提）
        'ai_tools' => filter_var(env('AI_STUDIO_AI_TOOLS', true), FILTER_VALIDATE_BOOL),
        // 深度思考：多给多少输出额度（思考过程也算在输出里）、单次请求放宽到多少秒、一批超过几项就不逐项深度思考
        'deep_extra_tokens' => (int) env('AI_STUDIO_DEEP_EXTRA_TOKENS', 12000),
        'deep_timeout' => (int) env('AI_STUDIO_DEEP_TIMEOUT', 300),
        'deep_batch_max' => (int) env('AI_STUDIO_DEEP_BATCH_MAX', 12),
    ],

    /*
     * 熔断：主模型在 window 秒内失败 failures 次（每次都是客户端内部重试完仍失败），就歇 rest 秒，
     * 期间新调用直接从备模型开始；歇够了下一次调用先试主模型（探测），成了就切回。
     */
    'breaker' => [
        'failures' => (int) env('AI_MODELS_BREAKER_FAILURES', 3),
        'window' => (int) env('AI_MODELS_BREAKER_WINDOW', 300),
        'rest' => (int) env('AI_MODELS_BREAKER_REST', 300),
    ],

    // 「AI 模型主备」页「探测」的提问与输出上限（一次极小的真实调用，点数记到平台企业，XA · RA P1-2）
    'probe' => [
        'max_tokens' => (int) env('AI_MODELS_PROBE_MAX_TOKENS', 512),
    ],

    // 调 page-service「按需求书生成页面」内部接口（/api/v1/page-internal/*）的专用口令（XA · RA P2-11）：
    // 只写在 ai-service 与 page-service 两边（jdy2.conf 的 JDY2_PAGE_INTERNAL_AI_TOKEN，08 / 22 生成并写两边），
    // 不再用网关、写死系统也有的 AI_INTERNAL_TOKEN。没配 = 不调（自定义页面停在「待生成」）。
    'page_service' => [
        'internal_token' => trim((string) env('PAGE_INTERNAL_AI_TOKEN', '')),
    ],

    // 手动切换（平台管理员在「AI 模型主备」页里点）的读缓存秒数
    'pin_cache_seconds' => (int) env('AI_MODELS_PIN_CACHE', 15),

    /*
     * 企业「外部 AI 授权」对附件与联网的约束（AIK 集成；总控 / 用户拍板：默认开启）：
     *   没有授权记录 = 允许；超管在「外部 AI 授权」（ai_company_consents）里明确关闭 allow_external_ai = 禁止附件与联网，
     *   有记录时图片 / 文档再分别看 allow_images / allow_files。「AI 系统设置」里的附件 / 联网开关（ai_context_settings，默认开）照旧叠加。
     * 设 false = 完全不看外部 AI 授权，只看 AI 系统设置里的开关。
     */
    'consent' => [
        'required' => filter_var(env('AI_CONTEXT_REQUIRE_CONSENT', true), FILTER_VALIDATE_BOOL),
    ],

    /*
     * 附件（A5）：studio 对话框上传的图片与文档。文件存 ai-service 私有存储（storage/app 下，只本企业可见）。
     */
    'attachments' => [
        'disk' => (string) env('AI_ATTACH_DISK', 'local'),
        'dir' => 'ai-attachments',
        'max_file_mb' => (float) env('AI_ATTACH_MAX_FILE_MB', 10),
        // 附件跟着每条消息走（契约 30），一个会话会陆续传很多次，所以会话上限放宽；单条消息另有上限
        'max_session_mb' => (float) env('AI_ATTACH_MAX_SESSION_MB', 100),
        'max_files' => (int) env('AI_ATTACH_MAX_FILES', 50),
        'max_per_message' => (int) env('AI_ATTACH_MAX_PER_MESSAGE', 10),
        // 发送时附件还在识别：任务里最多等多少秒
        'wait_seconds' => (int) env('AI_ATTACH_WAIT_SECONDS', 90),
        // 每企业所有会话合计的附件总量上限（MB；0 = 不限）与保留天数（ai:attachments-prune 每天清理；XA · RA P2-8）
        'max_company_mb' => (float) env('AI_ATTACH_MAX_COMPANY_MB', 2048),
        'retention_days' => (int) env('AI_ATTACH_RETENTION_DAYS', 90),
        'image_ext' => ['png', 'jpg', 'jpeg', 'webp'],
        'doc_ext' => ['pdf', 'docx', 'xlsx', 'pptx', 'csv', 'txt', 'md'],
        // 抽出来的正文最多留多少字（送模型整理摘要也按这个截）
        'max_text_chars' => (int) env('AI_ATTACH_MAX_TEXT_CHARS', 60000),
        // 文件抽取按次计费的点数（Kimi 文件解析目前限时免费，默认 0；模型整理摘要按 token 正常计费）
        'points_per_file' => (float) env('AI_ATTACH_POINTS_PER_FILE', 0),
        // 解析完是否删掉 Kimi 那边的文件（组织存储有上限）
        'delete_remote' => filter_var(env('AI_ATTACH_DELETE_REMOTE', true), FILTER_VALIDATE_BOOL),
    ],

    /*
     * 联网调研（A4）。driver：
     *   tools    POST {base}/tools/search（Kimi 官方 REST 搜索，按次计费；当前文档推荐）
     *   builtin  $web_search builtin_function 回合（旧接入方式；官方文档已不再列出，留作兼容）
     */
    'research' => [
        'enabled' => filter_var(env('AI_RESEARCH_ENABLED', true), FILTER_VALIDATE_BOOL),
        'driver' => (string) env('AI_RESEARCH_DRIVER', 'tools'),
        'search_path' => (string) env('KIMI_SEARCH_PATH', 'tools/search'),
        'results_per_query' => (int) env('AI_RESEARCH_RESULTS', 6),
        'timeout' => (int) env('AI_RESEARCH_TIMEOUT', 30),
        // 每会话最多搜索几次、最多花多少点（含整理笔记的 token 点数估算）
        'max_per_session' => (int) env('AI_RESEARCH_MAX_PER_SESSION', 6),
        'max_points_per_session' => (float) env('AI_RESEARCH_MAX_POINTS_PER_SESSION', 30),
        // 一次自主调研最多拆几个检索词
        'max_queries_per_round' => (int) env('AI_RESEARCH_MAX_QUERIES', 3),
        // 每次搜索按次计费的点数
        'points_per_search' => (float) env('AI_RESEARCH_POINTS_PER_SEARCH', 0.5),
    ],

    /*
     * 计划模式（契约 43）。
     *   atomic_sync：同步到在用系统「要么全改要么不改」（C 块，7.2）。开发服默认开；关掉 = 老逻辑（逐个尽力写，失败只记错）。
     *                领同步时按当时的开关定这一趟走哪种，记在 ai_gen_import_runs.sync_mode，中途改开关不影响已领的那一趟。
     *   atomic_sync_delete_rollback：删除段失败也整体退回（2026-12-17 开发服实测：删栏目是标记删除、可恢复且数据还在，
     *                打印模板 / 报表可按旧内容重建）。关掉 = 删除段失败不退回，标「同步没完成」，重试只把剩下的删完。
     */
    'plan' => [
        // 计划模式总开关（合并时加）：关掉 = 开关置灰、一律按「直接改」、不建计划、不拦「就这样做」、原型接口 404。
        // 已建的计划留在表里不动，再打开就接着用
        'enabled' => filter_var(env('AI_PLAN_MODE', true), FILTER_VALIDATE_BOOL),
        'atomic_sync' => filter_var(env('AI_PLAN_ATOMIC_SYNC', true), FILTER_VALIDATE_BOOL),
        'atomic_sync_delete_rollback' => filter_var(env('AI_PLAN_SYNC_DELETE_ROLLBACK', true), FILTER_VALIDATE_BOOL),
        // A 块（2.3）：草稿计划放这么多天没处理 → 过期（读时惰性判断）；结束的计划这么多天后清掉候选蓝图全文
        'ttl_days' => (int) env('AI_PLAN_TTL_DAYS', 7),
    ],
];
