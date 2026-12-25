<?php

use App\Http\Controllers\AclController;
use App\Http\Controllers\ArtifactsController;
use App\Http\Controllers\PublishController;
use App\Http\Controllers\SystemsController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ClarifyController;
use App\Http\Controllers\DemoDataController;
use App\Http\Controllers\ExpertController;
use App\Http\Controllers\ExpertKnowledgeController;
use App\Http\Controllers\FieldsController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InsightController;
use App\Http\Controllers\InsightReportController;
use App\Http\Controllers\MetaController;
use App\Http\Controllers\ModifyController;
use App\Http\Controllers\OutlineController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\PrecheckController;
use App\Http\Controllers\QuotaController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SpeechController;
use App\Http\Controllers\StudioController;
use App\Http\Controllers\ToolsController;
use App\Http\Controllers\TurnController;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use App\Http\Middleware\RequireInternalToken;
use Illuminate\Support\Facades\Route;

/*
 * 网关把 /api/v1/ai-generator/* 透传到这里的 /api/v1/ai/*，
 * 租户上下文通过 X-Company-Id / X-User-Id 请求头传入。
 *
 * 两个分组，「是不是内部接口」由分组决定，不再靠中间件里按请求路径猜（审计 Z-023：%xx 编码可绕过）：
 *   1. 内部回报接口：只挂 RequireInternalToken（X-Ai-Internal-Token）。调用方是本服务发布器回环、网关、hardsys。
 *      新增内部接口必须放进这个分组；RouteCoverageTest 会检查「内部形状的路由都在这组、业务路由都不在」。
 *   2. 业务接口：RequireGatewayToken（只接受网关转来的请求，受开关控制）→ AiAccessControl（谁能用）
 *      → PlanGate（能用多少：套餐 AI 额度 + 频率限流，并给同步调用打记账上下文）。
 */
Route::prefix('v1/ai')->middleware([RequireInternalToken::class])->group(function () {
    // 用量：GET 给网关套餐中心 / hardsys 判额，POST 给 hardsys 把一次模型调用记进同一本账
    Route::get('/internal/usage', [QuotaController::class, 'internal']);
    Route::post('/internal/usage', [QuotaController::class, 'record']);
    // 本企业所有 AI 托管的 system_app_id，网关据此把它们从手工配置页隐藏
    Route::get('/internal/managed-system-ids', [SystemsController::class, 'managedIds']);

    // 企业的外部 AI 授权（只读）：page-service 的页面助手在发样例数据、截图给模型前查
    Route::get('/internal/tools/consent', [ToolsController::class, 'consentInternal']);

    // 阶段 8：导入运行记录。调用方是发布器（回环），不是浏览器
    Route::post('/sessions/{session}/import-runs', [ImportController::class, 'claim'])->whereNumber('session');
    Route::get('/sessions/{session}/import-runs/latest', [ImportController::class, 'latest'])->whereNumber('session');
    Route::patch('/sessions/{session}/import-runs/{run}', [ImportController::class, 'progress'])->whereNumber('session')->whereNumber('run');
    Route::post('/sessions/{session}/import-runs/{run}/finish', [ImportController::class, 'finish'])->whereNumber('session')->whereNumber('run');

    // 工作台发布之后的差异同步
    Route::post('/sessions/{session}/sync-runs', [ImportController::class, 'claimSync'])->whereNumber('session');
    Route::post('/sessions/{session}/sync-runs/{run}/finish', [ImportController::class, 'finishSync'])->whereNumber('session')->whereNumber('run');

    // 发布后的演示数据：领一趟、逐表单来要行；进度与收尾走 import-runs/{run}
    Route::post('/sessions/{session}/demo-runs', [DemoDataController::class, 'claim'])->whereNumber('session');
    Route::post('/sessions/{session}/demo-data/rows', [DemoDataController::class, 'rows'])->whereNumber('session');
});

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, \App\Domain\CubeBuild\Http\BoundSessionGuard::class, PlanGate::class])->group(function () {
    Route::get('/meta', MetaController::class);

    // 套餐 AI 额度：本月已用 / 上限 / 分场景（internal 版在上面的内部分组里）
    Route::get('/quota', [QuotaController::class, 'me']);
    Route::get('/quota/ledger', [QuotaController::class, 'ledger']);

    // AI 工作台自己的权限名单（企业超管天然 admin）
    Route::get('/acl/me', [AclController::class, 'me']);
    Route::get('/acl/grants', [AclController::class, 'index']);
    Route::put('/acl/grants', [AclController::class, 'replace']);
    Route::get('/acl/candidates', [AclController::class, 'candidates']);

    // 「AI 系统设置」页：生成中 / 托管中清单，托管系统的渲染态可见成员
    Route::get('/systems', [SystemsController::class, 'index']);
    Route::get('/systems/{app}/access-members', [SystemsController::class, 'accessMembers'])->whereNumber('app');
    Route::put('/systems/{app}/access-members', [SystemsController::class, 'replaceAccessMembers'])->whereNumber('app');
    // 托管系统每张表单 / 页面的发布权限（权限类型 + 权限成员）：AI 托管系统在上游「CUBE 系统设置」里被隐藏，只能从这里配
    Route::get('/systems/{app}/columns', [SystemsController::class, 'columns'])->whereNumber('app');
    Route::get('/systems/{app}/columns/{column}/publish', [SystemsController::class, 'columnPublish'])->whereNumber('app')->whereNumber('column');
    Route::put('/systems/{app}/columns/{column}/publish', [SystemsController::class, 'saveColumnPublish'])->whereNumber('app')->whereNumber('column');
    Route::put('/sessions/{session}/product', [SystemsController::class, 'updateProduct'])->whereNumber('session');

    // 发布 / 同步 / 导入状态（原网关落库逻辑，已迁入本服务）
    Route::post('/sessions/{session}/publish', [PublishController::class, 'publish'])->whereNumber('session');
    Route::post('/sessions/{session}/sync', [PublishController::class, 'sync'])->whereNumber('session');
    Route::get('/sessions/{session}/import', [PublishController::class, 'status'])->whereNumber('session');
    Route::post('/sessions/{session}/import', [PublishController::class, 'run'])->whereNumber('session');
    Route::post('/sessions/{session}/import/abandon', [PublishController::class, 'abandon'])->whereNumber('session');
    Route::post('/sessions/{session}/demo-data', [PublishController::class, 'seedDemo'])->whereNumber('session');
    Route::delete('/sessions/{session}/demo-data', [PublishController::class, 'clearDemo'])->whereNumber('session');
    Route::get('/sessions/{session}/demo-data', [PublishController::class, 'demoSummary'])->whereNumber('session');

    /*
     * 领域专家与它们的知识包，供「基础设置 → AI 工作流管理」页面使用。
     * company_id 为 null 的内置专家全租户可读，只有平台公司能写
     * （网关透传 X-Platform-Company: 1 作依据）。
     */
    Route::get('/experts', [ExpertController::class, 'index']);
    Route::post('/experts', [ExpertController::class, 'store']);
    // 必须排在 /experts/{expert} 之前，否则 route-test 会被当成专家 id
    Route::post('/experts/route-test', [ExpertController::class, 'routeTest']);
    Route::get('/experts/{expert}', [ExpertController::class, 'show']);
    Route::put('/experts/{expert}', [ExpertController::class, 'update']);
    Route::delete('/experts/{expert}', [ExpertController::class, 'destroy']);

    // 投喂的资料：正文一律纯文本，docx/pdf/xlsx 在浏览器里解析完再提交
    Route::get('/experts/{expert}/knowledge', [ExpertKnowledgeController::class, 'index']);
    Route::post('/experts/{expert}/knowledge', [ExpertKnowledgeController::class, 'store']);
    Route::get('/experts/{expert}/knowledge/{knowledge}', [ExpertKnowledgeController::class, 'show']);
    Route::put('/experts/{expert}/knowledge/{knowledge}', [ExpertKnowledgeController::class, 'update']);
    Route::delete('/experts/{expert}/knowledge/{knowledge}', [ExpertKnowledgeController::class, 'destroy']);
    Route::post('/experts/{expert}/knowledge/{knowledge}/compile', [ExpertKnowledgeController::class, 'compile']);

    Route::get('/experts/{expert}/packs', [ExpertController::class, 'packs']);
    Route::post('/experts/{expert}/packs', [ExpertController::class, 'savePack']);
    Route::get('/experts/{expert}/packs/{version}', [ExpertController::class, 'pack']);
    Route::post('/experts/{expert}/packs/{version}/activate', [ExpertController::class, 'activatePack']);

    Route::get('/sessions', [SessionController::class, 'index']);
    Route::post('/sessions', [SessionController::class, 'store']);
    Route::get('/sessions/{session}', [SessionController::class, 'show']);
    Route::delete('/sessions/{session}', [SessionController::class, 'destroy']);

    Route::get('/sessions/{session}/messages', [SessionController::class, 'messages']);
    Route::get('/sessions/{session}/versions', [SessionController::class, 'versions']);
    Route::get('/sessions/{session}/versions/{version}', [SessionController::class, 'version']);
    Route::post('/sessions/{session}/expert', [SessionController::class, 'chooseExpert']);
    Route::post('/sessions/{session}/confirm', [SessionController::class, 'confirm']);
    Route::post('/sessions/{session}/revert', [SessionController::class, 'revert']);

    // 回合事件流：状态行 / 深度思考 / JSON 逐字 / 每张表单完成。写端在队列 worker 里
    Route::get('/sessions/{session}/events', [TurnController::class, 'index']);
    Route::get('/sessions/{session}/events/stream', [TurnController::class, 'stream']);

    // 阶段 1-2：需求澄清
    Route::get('/sessions/{session}/clarify', [ClarifyController::class, 'show']);
    Route::post('/sessions/{session}/clarify', [ClarifyController::class, 'generate']);
    Route::post('/sessions/{session}/clarify/answers', [ClarifyController::class, 'answers']);
    Route::post('/sessions/{session}/clarify/adopt-recommended', [ClarifyController::class, 'adoptRecommended']);

    // 阶段 3：应用名与栏目树
    Route::get('/sessions/{session}/outline', [OutlineController::class, 'show']);
    Route::post('/sessions/{session}/outline', [OutlineController::class, 'generate']);
    Route::put('/sessions/{session}/outline', [OutlineController::class, 'update']);

    // 阶段 4-5：表单字段与跨表单关联
    Route::get('/sessions/{session}/fields', [FieldsController::class, 'show']);
    Route::post('/sessions/{session}/fields', [FieldsController::class, 'generate']);
    Route::post('/sessions/{session}/fields/confirm', [FieldsController::class, 'confirm']);
    Route::get('/sessions/{session}/fields/{columnKey}', [FieldsController::class, 'form']);
    Route::put('/sessions/{session}/fields/{columnKey}', [FieldsController::class, 'update']);
    Route::post('/sessions/{session}/relations', [FieldsController::class, 'relations']);

    // 阶段 6：审批流、打印模板与数据工厂
    Route::get('/sessions/{session}/artifacts', [ArtifactsController::class, 'show']);
    Route::post('/sessions/{session}/artifacts', [ArtifactsController::class, 'generate']);
    Route::put('/sessions/{session}/artifacts', [ArtifactsController::class, 'update']);
    Route::post('/sessions/{session}/artifacts/confirm', [ArtifactsController::class, 'confirm']);
    Route::get('/sessions/{session}/artifacts/print/{index}', [ArtifactsController::class, 'printTemplate']);
    Route::get('/sessions/{session}/artifacts/data-flow/{index}', [ArtifactsController::class, 'dataFlow']);

    // 阶段 7：导入前校验
    Route::get('/sessions/{session}/precheck', [PrecheckController::class, 'show']);
    Route::post('/sessions/{session}/precheck', [PrecheckController::class, 'run']);
    Route::post('/sessions/{session}/precheck/confirm', [PrecheckController::class, 'confirm']);

    /*
     * 以下三组只服务「AI 生成表单（Beta）」工作台（会话 mode=studio）。
     * 老向导的会话调到这里会拿到 422：它的契约是逐阶段人工确认，不该被
     * 自动推进或旁路修改改掉状态。
     */
    Route::get('/sessions/{session}/studio', [StudioController::class, 'show']);
    Route::post('/sessions/{session}/pipeline/advance', [PipelineController::class, 'advance']);
    Route::post('/sessions/{session}/pipeline/start', [PipelineController::class, 'start']);
    Route::get('/sessions/{session}/pipeline/status', [PipelineController::class, 'status']);
    Route::post('/sessions/{session}/pipeline/stop', [PipelineController::class, 'stop']);
    Route::post('/sessions/{session}/pipeline/stream', [PipelineController::class, 'stream']);
    Route::post('/sessions/{session}/pipeline/autofix', [PipelineController::class, 'autofix']);
    Route::post('/sessions/{session}/pipeline/fill-missing', [PipelineController::class, 'fillMissing']);
    Route::post('/sessions/{session}/modify', [ModifyController::class, 'store']);

    // E3：生成后的检查器。都不调模型、不扣点；不用管 / 恢复 / 一键修
    Route::get('/sessions/{session}/review', [ReviewController::class, 'show'])->whereNumber('session');
    Route::post('/sessions/{session}/review/dismiss', [ReviewController::class, 'dismiss'])->whereNumber('session');
    Route::post('/sessions/{session}/review/restore', [ReviewController::class, 'restore'])->whereNumber('session');
    Route::post('/sessions/{session}/review/fix', [ReviewController::class, 'fix'])->whereNumber('session');
    Route::post('/sessions/{session}/review/skip', [ReviewController::class, 'skip'])->whereNumber('session');
    // 扩展中心：识别建议「加上 / 不用」，不调模型
    Route::post('/sessions/{session}/ext-suggest/accept', [\App\Http\Controllers\ExtensionSuggestController::class, 'accept'])->whereNumber('session');
    Route::post('/sessions/{session}/ext-suggest/dismiss', [\App\Http\Controllers\ExtensionSuggestController::class, 'dismiss'])->whereNumber('session');

    // 对话统一入口：由意图路由决定直接改 / 先出方案 / 回答 / 反问；方案卡片上的按钮
    Route::post('/sessions/{session}/chat', [ChatController::class, 'chat']);
    Route::get('/sessions/{session}/proposals/pending', [ChatController::class, 'pending']);
    Route::post('/sessions/{session}/proposals/{proposal}/answer', [ChatController::class, 'answer']);
    Route::post('/sessions/{session}/proposals/{proposal}/refine', [ChatController::class, 'refine']);
    Route::post('/sessions/{session}/proposals/{proposal}/accept', [ChatController::class, 'accept']);
    Route::post('/sessions/{session}/proposals/{proposal}/reject', [ChatController::class, 'reject']);

    /*
     * AI 问数：对已发布的 AI 托管系统用自然语言查数、分析、出报告。
     * 只读；数据范围按提问者在各表单上的 effective-access 收口。
     */
    Route::get('/insight/systems', [InsightController::class, 'systems']);
    Route::get('/insight/systems/{app}/semantics', [InsightController::class, 'semantics'])->whereNumber('app');
    Route::post('/insight/systems/{app}/semantics/refresh', [InsightController::class, 'refreshSemantics'])->whereNumber('app');

    Route::get('/insight/sessions', [InsightController::class, 'sessions']);
    Route::post('/insight/sessions', [InsightController::class, 'createSession']);
    Route::get('/insight/sessions/{session}', [InsightController::class, 'showSession'])->whereNumber('session');
    Route::delete('/insight/sessions/{session}', [InsightController::class, 'destroySession'])->whereNumber('session');
    Route::get('/insight/sessions/{session}/turns', [InsightController::class, 'turns'])->whereNumber('session');
    Route::post('/insight/sessions/{session}/chat', [InsightController::class, 'chat'])->whereNumber('session');
    Route::post('/insight/sessions/{session}/chat/stream', [InsightController::class, 'stream'])->whereNumber('session');
    Route::get('/insight/sessions/{session}/turns/{turn}', [InsightController::class, 'turn'])->whereNumber('session')->whereNumber('turn');
    Route::post('/insight/sessions/{session}/turns/{turn}/cancel', [InsightController::class, 'cancel'])->whereNumber('session')->whereNumber('turn');

    // 数据报告：后台生成 + Word 导出（创建 / 重生成需要 editor 以上，见 AiAccessControl）
    Route::get('/insight/reports', [InsightReportController::class, 'index']);
    Route::post('/insight/reports', [InsightReportController::class, 'store']);
    Route::get('/insight/reports/{report}', [InsightReportController::class, 'show'])->whereNumber('report');
    Route::delete('/insight/reports/{report}', [InsightReportController::class, 'destroy'])->whereNumber('report');
    Route::post('/insight/reports/{report}/regenerate', [InsightReportController::class, 'regenerate'])->whereNumber('report');
    Route::get('/insight/reports/{report}/export', [InsightReportController::class, 'export'])->whereNumber('report');

    /*
     * AI 小工具：企业自建「入参 → AI → 出参」能力，挂在表单字段上使用。
     * 搭建面需要 AI 权限 write；使用面（列表 / resolve / run / estimate / feedback / 自己的运行记录）任何登录成员可用，
     * 运行时按栏目 effective-access 核验可写（见 AiAccessControl::toolsMemberOpen 与 ToolsController::run）。
     * 固定路径必须排在 /tools/{tool} 之前。
     */
    // 表单设计器「用一句话设置」（product/54 第二节）：parse 固定规则不扣点，ask 调模型
    Route::post('/formula-assist/parse', [\App\Http\Controllers\FormulaAssistController::class, 'parse']);
    Route::post('/formula-assist/ask', [\App\Http\Controllers\FormulaAssistController::class, 'ask']);

    Route::get('/tools/templates', [ToolsController::class, 'templates']);
    Route::get('/tools/consent', [ToolsController::class, 'consent']);
    Route::put('/tools/consent', [ToolsController::class, 'saveConsent']);
    Route::post('/tools/draft', [ToolsController::class, 'draft']);
    Route::post('/tools/resolve', [ToolsController::class, 'resolve']);
    Route::get('/tools/runs/{run}', [ToolsController::class, 'showRun'])->whereNumber('run');
    Route::post('/tools/runs/{run}/feedback', [ToolsController::class, 'feedback'])->whereNumber('run');
    Route::get('/tools/batches/{batch}', [ToolsController::class, 'showBatch'])->whereNumber('batch');
    Route::post('/tools/batches/{batch}/cancel', [ToolsController::class, 'cancelBatch'])->whereNumber('batch');

    // 扩展中心：说话生成（product/76 第 4 节）。参数名不用 session，免得和搭系统的会话混
    Route::get('/tools/build-sessions', [\App\Http\Controllers\ExtensionBuildController::class, 'index']);
    Route::post('/tools/build-sessions', [\App\Http\Controllers\ExtensionBuildController::class, 'store']);
    Route::get('/tools/build-sessions/{build}', [\App\Http\Controllers\ExtensionBuildController::class, 'show'])->whereNumber('build');
    Route::post('/tools/build-sessions/{build}/messages', [\App\Http\Controllers\ExtensionBuildController::class, 'message'])->whereNumber('build');
    Route::post('/tools/build-sessions/{build}/trial', [\App\Http\Controllers\ExtensionBuildController::class, 'trial'])->whereNumber('build');
    Route::post('/tools/build-sessions/{build}/confirm', [\App\Http\Controllers\ExtensionBuildController::class, 'confirm'])->whereNumber('build');
    Route::post('/tools/build-sessions/{build}/publish', [\App\Http\Controllers\ExtensionBuildController::class, 'publish'])->whereNumber('build');
    Route::post('/tools/build-sessions/{build}/bound', [\App\Http\Controllers\ExtensionBuildController::class, 'bound'])->whereNumber('build');
    Route::post('/tools/build-sessions/{build}/close', [\App\Http\Controllers\ExtensionBuildController::class, 'close'])->whereNumber('build');

    Route::get('/tools', [ToolsController::class, 'index']);
    Route::post('/tools', [ToolsController::class, 'store']);
    Route::get('/tools/{tool}', [ToolsController::class, 'show'])->whereNumber('tool');
    Route::put('/tools/{tool}', [ToolsController::class, 'update'])->whereNumber('tool');
    Route::delete('/tools/{tool}', [ToolsController::class, 'destroy'])->whereNumber('tool');
    Route::post('/tools/{tool}/publish', [ToolsController::class, 'publish'])->whereNumber('tool');
    // 试跑结果由人点「都对」：发布的凭据
    Route::post('/tools/{tool}/trials/{run}/confirm', [ToolsController::class, 'confirmTrial'])->whereNumber('tool')->whereNumber('run');
    Route::post('/tools/{tool}/status', [ToolsController::class, 'setStatus'])->whereNumber('tool');
    Route::get('/tools/{tool}/versions', [ToolsController::class, 'versions'])->whereNumber('tool');
    Route::get('/tools/{tool}/versions/{version}', [ToolsController::class, 'version'])->whereNumber('tool')->whereNumber('version');
    Route::post('/tools/{tool}/versions/{version}/restore', [ToolsController::class, 'restore'])->whereNumber('tool')->whereNumber('version');
    Route::post('/tools/{tool}/test', [ToolsController::class, 'test'])->whereNumber('tool');
    Route::post('/tools/{tool}/refine', [ToolsController::class, 'refine'])->whereNumber('tool');
    Route::post('/tools/{tool}/estimate', [ToolsController::class, 'estimate'])->whereNumber('tool');
    Route::post('/tools/{tool}/batch/estimate', [ToolsController::class, 'batchEstimate'])->whereNumber('tool');
    Route::post('/tools/{tool}/batch', [ToolsController::class, 'batchStart'])->whereNumber('tool');
    Route::post('/tools/{tool}/run', [ToolsController::class, 'run'])->whereNumber('tool');
    Route::get('/tools/{tool}/runs', [ToolsController::class, 'runs'])->whereNumber('tool');

    /*
     * 语音转文字（表单输入框的「语音输入」）：任何登录成员可用（AiAccessControl），
     * 不占 AI 额度（PlanGate::FREE），自己按识别的时长记 billing 的 asr_minutes（Speech\SpeechService）。
     */
    Route::get('/speech/status', [SpeechController::class, 'status']);
    Route::post('/speech/recognize', [SpeechController::class, 'recognize']);
});

require __DIR__.'/market.php'; // 应用市场（MG）：installer 内部口 + 市场工具防复制，须在业务路由之后加载
require __DIR__.'/ai_context.php'; // AG1（契约 17）：模型主备、附件、联网调研
require __DIR__.'/ai_rules.php'; // AG2（契约 17）：生成规则、能力匹配、自定义页面需求书
require __DIR__.'/customer_stats.php'; // W3（契约 22）：客户中心统计内部口（custops 调）
require __DIR__.'/platform_content.php'; // X4（契约 23）：平台 AI 内容库（提示词 / 模式库 / 专家用量）
require __DIR__.'/guide.php'; // 平台教程问答：提问与资料库管理（只给平台管理员）
require __DIR__.'/studio_chat.php'; // B1（契约 30）：工作台对话核心
require __DIR__.'/studio_actions.php'; // B3（契约 30）：待确认操作、记忆库、规则批量添加
require __DIR__.'/studio_experts.php'; // B4（契约 30）：专家团队
require __DIR__.'/cube_build.php'; // 契约 37：AI 鼠标搭建（开关默认关）
require __DIR__.'/studio_plan.php'; // 契约 43：计划模式（原型数据、记住模式、处理会失效项）
require __DIR__.'/composer.php'; // E4：输入框的「/」菜单和「@」选人（要排在最后：给上面的说话 / 发布接口加核实）
