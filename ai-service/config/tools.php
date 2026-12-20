<?php

/*
 * AI 小工具（表单字段上的「识别 / 提取 / 判断」能力）。
 *
 * 工具 = 入参 + 出参 + 处理逻辑，企业自己搭或从内置模板复制；挂到表单字段上运行。
 * 所有模型调用照旧经 DeepSeekClient 记入 ai_usage_ledger（scene = tool）；
 * 腾讯 OCR 不产生 token，按下面的固定点数直接记一行账。
 */
$provider = strtolower(trim((string) env('AI_PROVIDER', 'deepseek')));
if (! in_array($provider, ['deepseek', 'zhipu'], true)) {
    $provider = 'deepseek';
}

/*
 * 看图用哪家：主供应商是智谱就用智谱；主供应商是 DeepSeek（没有多模态模型）但配了 ZHIPU_API_KEY，
 * 自动借智谱的 glm-4.6v 看图（只有带图的小工具走它，其它调用照旧）。AI_TOOL_VISION_PROVIDER 可强制指定。
 */
// 隐患识别服务的地址是不是 http://（E05 P1-1：服务商名单和下面的服务说明要按实际协议写，不能一处说明文、一处说 HTTPS）
$hazardPlainHttp = str_starts_with(strtolower(trim((string) env('HAZARD_API_URL', ''))), 'http://');

$visionProvider = strtolower(trim((string) env('AI_TOOL_VISION_PROVIDER', '')));
if (! in_array($visionProvider, ['deepseek', 'zhipu'], true)) {
    $visionProvider = $provider === 'zhipu' || trim((string) env('ZHIPU_API_KEY', '')) !== '' ? 'zhipu' : 'deepseek';
}
$visionByProvider = [
    'deepseek' => [
        'label' => 'DeepSeek',
        'api_key' => (string) env('DEEPSEEK_API_KEY', ''),
        'base_url' => rtrim((string) env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'), '/'),
        'api_prefix' => 'v1',
        'model' => (string) env('DEEPSEEK_VISION_MODEL', ''),
    ],
    'zhipu' => [
        'label' => '智谱',
        'api_key' => (string) env('ZHIPU_API_KEY', ''),
        'base_url' => rtrim((string) env('ZHIPU_BASE_URL', 'https://open.bigmodel.cn/api/paas/v4'), '/'),
        'api_prefix' => '',
        'model' => (string) env('ZHIPU_VISION_MODEL', 'glm-4.6v'),
    ],
];

return [

    /*
     * 看图的模型。工具带图片入参且不是标准证照时走这个模型（OpenAI 兼容多模态 content 数组）。
     * 留空 → 带图的工具会提示「未配置视觉模型」。
     */
    'vision_model' => (string) env('AI_TOOL_VISION_MODEL', $visionByProvider[$visionProvider]['model']),

    // 看图的供应商连接参数（与主供应商相同时复用同一个客户端，见 Tools\Runtime\VisionProvider）
    'vision' => ['provider' => $visionProvider, 'main_provider' => $provider] + $visionByProvider[$visionProvider],

    // 文本类工具用的快档 / 思考档模型；留空用 deepseek.model / deepseek.reasoner_model
    'fast_model' => (string) env('AI_TOOL_FAST_MODEL', ''),
    'thinking_model' => (string) env('AI_TOOL_THINKING_MODEL', ''),

    'temperature' => (float) env('AI_TOOL_TEMPERATURE', 0.1),
    'max_tokens' => (int) env('AI_TOOL_MAX_TOKENS', 4096),
    // 出参不合规时把违规项回灌给模型修正的最大轮数（0 = 不修）
    'max_repair_rounds' => (int) env('AI_TOOL_MAX_REPAIR_ROUNDS', 1),

    // 入参展平后送给模型的字符上限（超出截断并在提示词里注明）
    'max_input_chars' => (int) env('AI_TOOL_MAX_INPUT_CHARS', 20000),

    'image' => [
        // 一次运行最多带几张图、单张上限（MB）
        'max_count' => (int) env('AI_TOOL_IMAGE_MAX_COUNT', 6),
        'max_mb' => (int) env('AI_TOOL_IMAGE_MAX_MB', 10),
        'timeout' => (int) env('AI_TOOL_IMAGE_TIMEOUT', 20),
        /*
         * 允许抓取的图片域名（逗号分隔，留空 = 只允许本站 / OSS）。防止把工具当成内网探针。
         * 本站地址 JDY2_PUBLIC_BASE 与 OSS_PUBLIC_URL 自动加入白名单。
         */
        'allow_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_TOOL_IMAGE_ALLOW_HOSTS', ''))))),
        'public_base' => (string) env('JDY2_PUBLIC_BASE', ''),
        'oss_public_url' => (string) env('OSS_PUBLIC_URL', ''),
        // 本地上传目录（相对 URL /storage/... 直接读文件，不绕一圈 HTTP）
        'local_public_root' => (string) env('AI_TOOL_LOCAL_PUBLIC_ROOT', ''),
    ],

    /*
     * 抓取外部地址的总规则（Runtime\SafeHttpFetcher，图片与附件共用）。
     * allow_public=false 时只允许本站 / OSS / AI_TOOL_IMAGE_ALLOW_HOSTS 白名单；默认 true（表单里可能贴外链图）。
     * 不管开不开，内网、回环、链路本地地址都拒绝，重定向逐跳校验。
     */
    'fetch' => [
        'allow_public' => filter_var(env('AI_TOOL_FETCH_ALLOW_PUBLIC', true), FILTER_VALIDATE_BOOL),
    ],

    // 文件入参抽文本（第四批）：Word / Excel / PDF / 纯文本
    'file' => [
        'max_mb' => (int) env('AI_TOOL_FILE_MAX_MB', 15),
        // docx / xlsx 解压后的总大小与条目数上限（防压缩炸弹，下载上限只管压缩包本身）
        'max_unzip_mb' => (int) env('AI_TOOL_FILE_MAX_UNZIP_MB', 100),
        'max_zip_entries' => (int) env('AI_TOOL_FILE_MAX_ZIP_ENTRIES', 2000),
        'timeout' => (int) env('AI_TOOL_FILE_TIMEOUT', 30),
        'max_extract_chars' => (int) env('AI_TOOL_FILE_MAX_EXTRACT_CHARS', 30000),
    ],

    // 列表批量运行（第四批）
    'batch' => [
        'max_items' => (int) env('AI_TOOL_BATCH_MAX_ITEMS', 50),
        'keep_days' => (int) env('AI_TOOL_BATCH_KEEP_DAYS', 30),
    ],

    'ocr' => [
        'secret_id' => (string) env('TENCENT_OCR_SECRET_ID', ''),
        'secret_key' => (string) env('TENCENT_OCR_SECRET_KEY', ''),
        'region' => (string) env('TENCENT_OCR_REGION', 'ap-guangzhou'),
        'timeout' => (int) env('TENCENT_OCR_TIMEOUT', 30),
        // 每次标准证照识别记多少点（腾讯按次计费，这里折成点）
        'points' => (float) env('AI_TOOL_OCR_POINTS', 0.5),
    ],

    /*
     * 隐患识别（logic.mode = hazard）：照片和说明交给专用的隐患识别服务，回来的是一条条隐患和法规、标准依据。
     * 地址和密钥只放 .env，不进工具定义、不回给前端；没配就不出「隐患识别」模板，已有的工具运行时报「还没有配置」。
     * 一次识别要等几十秒，和工作流一样先受理、进队列、前端轮询（async）；对方同时只处理两个请求，正忙时等一会儿再问。
     */
    'hazard' => [
        'base_url' => rtrim((string) env('HAZARD_API_URL', ''), '/'),
        'key' => (string) env('HAZARD_API_KEY', ''),
        'timeout' => (int) env('HAZARD_API_TIMEOUT', 150),
        // 每次识别记多少点（对方按次算，这里折成点）
        'points' => (float) env('AI_TOOL_HAZARD_POINTS', 5),
        'async' => filter_var(env('AI_TOOL_HAZARD_ASYNC', true), FILTER_VALIDATE_BOOL),
        'busy_retries' => (int) env('HAZARD_API_BUSY_RETRIES', 6),
        'busy_wait' => (int) env('HAZARD_API_BUSY_WAIT', 8),
    ],

    /*
     * 工作流处理方式（logic.mode = workflow）。
     * async：填表侧 / 测试台的运行走队列，接口立刻返回 202，前端轮询 GET /tools/runs/{id}；
     *        关掉就和单步处理一样同步等结果（网关超时 60 秒，只适合排查问题）。批量运行本来就在队列里，不受影响。
     * queue：单独一条队列，和「生成系统」的长任务分开，免得互相堵。worker 见 /etc/cron.d/jdy2-ai-tool-worker。
     */
    'workflow' => [
        'async' => filter_var(env('AI_TOOL_WORKFLOW_ASYNC', true), FILTER_VALIDATE_BOOL),
        'queue' => (string) env('AI_TOOL_WORKFLOW_QUEUE', 'ai-tools'),
        // 一次运行的总时长上限（秒）：到点后不再开始下一个节点
        'max_seconds' => (int) env('AI_TOOL_WORKFLOW_MAX_SECONDS', 180),
        // 单个节点输出的大小上限（KB）
        'max_step_output_kb' => (int) env('AI_TOOL_WORKFLOW_MAX_STEP_KB', 200),
        // 排队 / 运行超过这么久还没结果，查询时按失败处理（worker 挂了或被重启）
        'stale_seconds' => (int) env('AI_TOOL_WORKFLOW_STALE_SECONDS', 600),
    ],

    /*
     * 运行前核验「这个人对这个栏目可写」（company-service effective-access）。
     * 查不到当作不可写（fail closed）；测试环境排查时可临时关掉。
     */
    'check_column_access' => filter_var(env('AI_TOOL_CHECK_COLUMN_ACCESS', true), FILTER_VALIDATE_BOOL),

    // 运行记录保留天数（清理任务用）
    'runs_keep_days' => (int) env('AI_TOOL_RUNS_KEEP_DAYS', 90),

    // 开跑前要求的最低余额（点），与 deepseek.quota.min_points 同义，PlanGate 用
    'min_points' => (float) env('AI_QUOTA_MIN_TOOL', 1),

    /*
     * 外部 AI「授权后启用」（业务方案 §7.2，第三批）。
     * default_allow：没有授权行时是否视为全部允许 —— 生产默认 false；5174 这类测试环境可用 AI_TOOL_CONSENT_DEFAULT_ALLOW=true 放开。
     * providers：可勾选的服务商键 → 展示名；terms：授权前必须向超管明示的第三方服务说明（逐条）。
     */
    'consent' => [
        'default_allow' => filter_var(env('AI_TOOL_CONSENT_DEFAULT_ALLOW', false), FILTER_VALIDATE_BOOL),
        'providers' => [
            'deepseek' => 'DeepSeek（文本 / 推理）',
            'zhipu' => '智谱 GLM（看图）',
            'tencent-ocr' => '腾讯云 OCR（标准证照）',
            // 表单输入框的「语音输入」（config/speech.php）：录音发到腾讯云转成文字
            'tencent-asr' => '腾讯云语音识别（语音输入转文字）',
            // 地址是 http:// 时照实写明（下面的服务说明第一条说的是 HTTPS，这一家现在不是）
            'hazard-api' => '隐患识别服务（现场照片识别隐患、查法规和标准依据）'
                .($hazardPlainHttp ? '——目前走 HTTP 明文传输，不是 HTTPS' : ''),
        ],
        'terms' => [
            ($hazardPlainHttp
                ? '图片、文字会送到所选服务商的接口处理：DeepSeek、智谱、腾讯云走 HTTPS；隐患识别服务目前走 HTTP 明文（传输途中不加密），介意的话不要勾选它。'
                : '图片、文字会以 HTTPS 送到所选服务商的接口处理。')
                .'平台运行记录只保留文件名、识别结果与前 500 字输入，不保存原图。',
            '服务商可能按其隐私政策在境内服务器短期留存请求日志用于故障排查；平台已选择「不用于模型训练」的接口模式，但无法代服务商作最终承诺。',
            '涉及姓名、证件号、联系方式等个人信息的工具需单独授权「个人信息处理」；身份证识别模板暂不开放。',
            '随时可以在此关闭授权；关闭后已挂在表单上的小工具会提示「企业未授权」并停止调用，不影响已写入的数据。',
        ],
    ],

];
