<?php

namespace App\Http\Middleware;

use App\Billing\AiBilling;
use App\Billing\PointsGate;
use App\Billing\QuotaException;
use App\Billing\QuotaReservations;
use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\StudioSender;
use App\Extensions\Build\BuildGate;
use App\Http\Support\RouteRel;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use App\Models\AiInsightSession;
use App\Models\AiReport;
use App\Models\AiTool;
use App\Domain\Generation\Publishing\PublishChat;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * 套餐额度闸门（挂在 AiAccessControl 之后）。
 *
 *  1. 给这次请求打上记账上下文（企业 / 用户 / 场景），同步调用模型的接口（问数流式、修改等）据此落账。
 *  2. 会花钱的写操作开始前：
 *     a. 频率限流（按「企业 + 用户」和按企业，每分钟次数）→ 429 AI_RATE_LIMITED；
 *     b. 判额并预占：套餐额度 0 → 403 AI_NOT_IN_PLAN；用完 / 余额不够起步 → 409 AI_QUOTA_EXCEEDED。
 *     GET / HEAD、不调模型的写操作（确认 / 回滚 / 权限名单 / 取消 / 删除 / 不带演示数据的发布）一律放行。
 *  3. 进行中不中断（原则：不半途而废）；长动作（流水线 / 演示数据 / 报告 / 编译知识）要求起步余额，避免跑一半被掐。
 *
 * 这里只是「预检」：真正的底线在执行层（Billing\QuotaGuard，模型客户端调用前再判一次），
 * 所以清单漏了一条也只是少了友好提示和预占，不会变成不限量的入口。
 * 清单按「路由定义」匹配（RouteRel，参数位是 *），不看请求路径原文（审计 Z-023 / Z-045）。
 * tests/Feature/RouteCoverageTest 保证每条非 GET 路由要么在 COSTLY 里、要么在 FREE 里 —— 新增路由必须二选一。
 *
 * 接 billing-service 以后（契约 §3）：
 *  - 写操作先过功能开关（sessions / systems / experts / acl → f_ai_studio，insight → f_ai_insight，tools → f_ai_tools），
 *    关着回 403 FEATURE_NOT_IN_PLAN（billing 原文）；读操作照常；
 *  - 流水线开工占一个 ai_concurrent_runs 槽位（满了 409 CONCURRENCY_LIMIT），任务结束（RunPipelineJob）或请求没成时还。
 */
class PlanGate
{
    /** 请求属性：控制器发现这次没有真的开工（重复提交），预占要还掉 */
    public const NO_CHARGE = 'ai_no_charge';

    /** 请求属性：这一问已经收过，只还原来那一轮，不许开工（没有限流、没有冻结点数） */
    public const REPLAY = 'ai_replay';

    /** 请求属性：这次请求自己放的那笔预占的编号 */
    private const HELD = 'ai_held_reservation';

    /**
     * 会调模型的写操作：路由模板正则 → [scene, min_points 配置键|null]。按顺序匹配。
     *
     * @var list<array{0:string,1:string,2:?string}>
     */
    public const COSTLY = [
        // 契约 37：点「开始搭建」会接着画没画完的图纸；没有真的派任务时控制器把预占还回去
        ['#^cube-build/runs$#', UsageContext::SCENE_GENERATE, 'pipeline'],
        ['#^sessions/\*/pipeline/(start|advance|stream)$#', UsageContext::SCENE_GENERATE, 'pipeline'],
        ['#^sessions/\*/(clarify|outline|fields|relations|artifacts|precheck)$#', UsageContext::SCENE_GENERATE, null],
        ['#^sessions/\*/clarify/(answers|adopt-recommended)$#', UsageContext::SCENE_GENERATE, null],
        ['#^sessions/\*/pipeline/(autofix|fill-missing)$#', UsageContext::SCENE_MODIFY, null],
        ['#^sessions/\*/modify$#', UsageContext::SCENE_MODIFY, null],
        // 契约 43：resolve（处理会失效项）= 说一句固定的话再出一版，和 refine 一样调模型
        ['#^sessions/\*/(chat|proposals/\*/(answer|refine|resolve))$#', UsageContext::SCENE_CHAT, null],
        ['#^sessions/\*/demo-data$#', UsageContext::SCENE_DEMO, 'demo'],
        ['#^sessions$#', UsageContext::SCENE_GENERATE, null],
        ['#^experts/\*/knowledge(/\*/compile)?$#', UsageContext::SCENE_EXPERT, 'expert'],
        ['#^experts/route-test$#', UsageContext::SCENE_EXPERT, null],
        ['#^insight/reports(/\*/regenerate)?$#', UsageContext::SCENE_REPORT, 'report'],
        ['#^insight/sessions/\*/chat(/stream)?$#', UsageContext::SCENE_INSIGHT, null],
        ['#^insight/systems/\*/semantics/refresh$#', UsageContext::SCENE_INSIGHT, null],
        // AI 小工具：运行 / 测试台 / 批量 / AI 生成与改写工具草稿都调模型
        ['#^tools/\*/(run|test|batch|refine)$#', UsageContext::SCENE_TOOL, 'tool'],
        ['#^tools/draft$#', UsageContext::SCENE_TOOL, 'tool'],
        // 扩展中心：说话生成。这一句其实不用调模型的，见 handle() 里的 BuildGate
        ['#^tools/build-sessions(/\*/(messages|trial))?$#', UsageContext::SCENE_TOOL, 'tool'],
        // 表单设计器「用一句话设置」：固定规则认不出、用户点了「让 AI 试试」
        ['#^formula-assist/ask$#', UsageContext::SCENE_TOOL, 'tool'],
        // AG1（契约 17）：附件识别（看图 / 文件抽取 + 整理摘要）、联网调研
        ['#^sessions/\*/(attachments|attachments/\*/retry|research)$#', UsageContext::SCENE_GENERATE, null],
        // AG2（契约 17）：重跑能力匹配、让 AI 重写自定义页面需求书
        ['#^sessions/\*/capability-fit/generate$#', UsageContext::SCENE_GENERATE, null],
        // R3：手动整理对话记忆（便宜模型把较早的对话并成要点）
        ['#^sessions/\*/conversation/compress$#', UsageContext::SCENE_CHAT, null],
        ['#^insight/sessions/\*/conversation/compress$#', UsageContext::SCENE_INSIGHT, null],
        ['#^sessions/\*/custom-pages/\*/generate-spec$#', UsageContext::SCENE_GENERATE, null],
    ];

    /**
     * 只在请求体带某个开关时才花钱的路由：路由模板 → [布尔入参, scene, min_points 配置键]。
     * 发布本身不调模型（额度用完也必须能发布已生成的系统），带 demo_data 才会去编演示数据。
     *
     * @var array<string, array{0:string,1:string,2:?string}>
     */
    public const COSTLY_WHEN = [
        'sessions/*/publish' => ['demo_data', UsageContext::SCENE_DEMO, 'demo'],
    ];

    /**
     * 明确不调模型的写操作（豁免名单）。和 COSTLY 一起必须覆盖全部非 GET 业务路由。
     *
     * @var list<string>
     */
    public const FREE = [
        // 契约 37：领步骤、交回执、执行权等都不调模型；频率由控制器单独限（不占生成的每分钟次数）
        '#^cube-build/(systems|runs)/\*/#',
        // 契约 30（B3）：确认 / 拒绝待执行操作、记忆库、批量添加规则。其中「造演示数据」会调模型，见 handle() 里的 actionScene()
        '#^sessions/\*/actions/\*/(confirm|reject)$#',
        '#^memories(/\*)?$#',
        '#^rules/batch$#',
        '#^acl/grants$#',
        '#^systems/\*/access-members$#',
        '#^systems/\*/columns/\*/publish$#',
        '#^sessions/\*$#',
        // PUT name：改系统名；PUT experts：增减参与专家（B4，不调模型）
        '#^sessions/\*/(product|expert|experts|name|confirm|revert)$#',
        '#^sessions/\*/(sync|import|import/abandon)$#',
        // PUT 人工改目录 / 产物、DELETE 清演示数据；同模板的 POST 在 COSTLY 里（见 COSTLY_POST_ONLY）
        '#^sessions/\*/(outline|artifacts|demo-data)$#',
        '#^sessions/\*/fields/\*$#',
        '#^sessions/\*/(fields|artifacts|precheck)/confirm$#',
        '#^sessions/\*/pipeline/stop$#',
        // E3：检查建议的不用管 / 找回 / 一键修，都是程序做的
        '#^sessions/\*/composer/approver-fix$#',
        '#^sessions/\*/review/(dismiss|restore|fix|skip)$#',
        '#^sessions/\*/ext-suggest/(accept|dismiss)$#',
        '#^sessions/\*/proposals/\*/(accept|reject)$#',
        // 契约 43：点开关记住「直接改 / 先看方案」，不调模型
        '#^sessions/\*/edit-mode$#',
        '#^experts(/\*)?$#',
        '#^experts/\*/knowledge/\*$#',
        '#^experts/\*/packs(/\*/activate)?$#',
        '#^insight/sessions(/\*)?$#',
        '#^insight/sessions/\*/turns/\*/cancel$#',
        '#^insight/reports/\*$#',
        // 「用一句话设置」的固定规则：不调模型，频率由控制器限
        '#^formula-assist/parse$#',
        '#^tools$#',
        '#^tools/(consent|resolve)$#',
        '#^tools/\*$#',
        '#^tools/\*/(publish|status|estimate|batch/estimate)$#',
        '#^tools/\*/versions/\*/restore$#',
        // 扩展中心：人确认试跑结果、对话里的确认 / 发布 / 挂上 / 不做了，都不调模型
        '#^tools/\*/trials/\*/confirm$#',
        '#^tools/build-sessions/\*/(confirm|publish|bound|close)$#',
        '#^tools/runs/\*/feedback$#',
        '#^tools/batches/\*/cancel$#',
        // AG1（契约 17）：删附件、企业联网 / 附件开关、平台模型主备的切换与探测（探测只给平台超管，点数记平台企业、不判额，XA）
        '#^sessions/\*/attachments/\*$#',
        '#^context/settings$#',
        // R3：清空对话记忆 / 新开话题，不调模型
        '#^sessions/\*/conversation/clear$#',
        '#^insight/sessions/\*/conversation/clear$#',
        '#^models/\*/(pin|probe)$#',
        '#^models/probe-providers$#',
        // AG2（契约 17）：生成规则增删改与开关、匹配表改判、改需求书；自定义页面「重新生成」的点数由 page-service 记
        '#^rules(/\*)?(/switch)?$#',
        '#^platform-rules(/\*)?$#',
        '#^sessions/\*/capability-fit/\*$#',
        '#^sessions/\*/custom-pages/\*(/publish)?$#',
        // 语音转文字：不调模型、不占 AI 额度；它按识别的时长记 billing 的 asr_minutes，预留和频率限制都在 Speech\SpeechService 里
        '#^speech/recognize$#',
        // X4（契约 23）：平台 AI 内容库（提示词草稿 / 双审 / 回滚、模式库、试跑）。试跑点数记平台企业、不判额（同模型探测），控制器限频
        '#^platform-content/(prompts|patterns)(/|$)#',
        // Y4（契约 24）：平台 AI 额度与限流设置、小工具模板库、自动绑定规则（含命中预览）——都不调模型
        '#^platform-content/(settings|tool-templates|bind-rules)(/|$)#',
        // 平台教程问答（product/guide）：只给平台管理员，点数记平台企业、不判额；每人每天次数与并发流由 GuideService / 控制器限制
        '#^platform-content/guide(/|$)#',
    ];

    /**
     * 同一个路由模板上 POST 花钱、PUT/DELETE 不花钱的那几条（POST = 让 AI 生成，PUT = 人工保存，DELETE = 清理）。
     *
     * @var list<string>
     */
    private const COSTLY_POST_ONLY = [
        '#^sessions/\*/(outline|artifacts|demo-data)$#',
    ];

    /** 不判额但要带记账上下文的只读 / 轻量接口按路径前缀猜场景 */
    private const SCENE_BY_PREFIX = [
        'insight/reports' => UsageContext::SCENE_REPORT,
        'insight' => UsageContext::SCENE_INSIGHT,
        'experts' => UsageContext::SCENE_EXPERT,
        'cube-build' => UsageContext::SCENE_GENERATE,
        'sessions' => UsageContext::SCENE_GENERATE,
        'tools' => UsageContext::SCENE_TOOL,
    ];

    public function __construct(
        private readonly QuotaService $quota,
        private readonly UsageContext $context,
        private readonly QuotaReservations $reservations,
        private readonly AiBilling $billing,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $rel = RouteRel::of($request) ?? '';
        $method = strtoupper($request->method());
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);

        if ($companyId > 0 && ! RouteRel::isInternal($rel)) {
            $this->context->set($companyId, $userId, $this->sceneOf($rel));
        }

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) || $companyId <= 0) {
            return $next($request);
        }

        // 功能开关：没开的功能只拦写操作（已有的数据照样能看）；billing 问不到时放行
        $feature = RouteRel::isInternal($rel) ? null : AiBilling::featureOf($rel);
        if ($feature !== null) {
            $this->billing->client()->feature($companyId, $feature, $userId);
        }

        $match = self::costly($rel, $method, static fn (string $flag): bool => $request->boolean($flag))
            ?? $this->actionScene($request, $rel, $companyId);
        if ($match === null) {
            return $next($request);
        }
        if ($rel === 'sessions/*/chat') {
            // 同一条消息重复提交（client_id 已收过）：控制器只会把原来的回合还回去，不限流、不判额、不预占
            $clientId = $request->input('client_id');
            if (is_string($clientId) && StudioSender::received($companyId, (int) $request->route('session', 0), $clientId)) {
                return $next($request);
            }
            // E3：问发布状态由程序照记录回答，不调模型：只限频率，不判额也不冻结点数（额度用完也要能问、能发布）
            if (($request->input('attachment_ids') ?? []) === [] && $this->asksPublish($companyId, (int) $request->route('session', 0), (string) $request->input('text', ''))) {
                return $this->rateLimited($companyId, $userId) ?? $next($request);
            }
            // 空白会话的第一句话就是需求，开的是「理解需求」，按生成算；点数模式下，目录还从没出来过时再说几句也一样
            if ($this->isBlankSession($companyId, (int) $request->route('session', 0))
                || (PointsGate::enabled() && $this->isBeforeOutline($companyId, (int) $request->route('session', 0)))) {
                $match = [UsageContext::SCENE_GENERATE, null];
            }
        }
        // 问数：手机流式没收到字会带同一个编号再问一次，收过的只还原来那一轮，不限流、不判额、不冻结；上次失败要重做的照常走下面
        if ($rel === 'insight/sessions/*/chat' || $rel === 'insight/sessions/*/chat/stream') {
            $clientId = $request->input('client_id');
            if (is_string($clientId) && \App\Insight\InsightService::received($companyId, $userId, (int) $request->route('session', 0), trim($clientId))) {
                $request->attributes->set(self::REPLAY, true);

                return $next($request);
            }
        }
        // 扩展中心的对话：认证照、点选项这些由程序回答，只限频率，不判额也不冻结点数
        if (str_starts_with($rel, 'tools/build-sessions') && app(BuildGate::class)->free($request, $rel, $companyId, $userId)) {
            $request->attributes->set(BuildGate::FREE, true);

            return $this->rateLimited($companyId, $userId) ?? $next($request);
        }
        [$scene, $minKey] = $match;
        $this->context->tag($scene);

        if (($limited = $this->rateLimited($companyId, $userId)) !== null) {
            return $limited;
        }

        // 统一点数（product/44，config/points.php）：按动作冻结点数，代替下面的算力点判额 + 预占
        if (PointsGate::enabled() && ! ($rel === 'sessions' && $request->boolean('blank'))) {
            return $this->handlePoints($request, $next, $rel, $method, $scene, $minKey, $companyId, $userId);
        }

        // 建空白会话不匹配专家、不调模型：只限频率，不判额也不预占
        if (! $this->quota->enforced() || ($rel === 'sessions' && $request->boolean('blank'))) {
            return $next($request);
        }

        $need = $minKey !== null ? max(0.0, (float) config("deepseek.quota.min_points.{$minKey}", 0)) : 0.0;
        // 同一人对同一对象的同一操作只占一笔预占（连点 / 重试不叠加）
        $actionKey = sha1($userId.'|'.$method.'|'.$request->decodedPath());
        /*
         * 目标对象（小工具 / 会话 / 报告）在本企业根本不存在时只判额、不预占（复核 R2-09）：
         * 以前不管对象在不在都先占一笔，普通成员对一串不存在的小工具 id 逐个点「运行」，
         * 一分钱不花就能把全企业的额度占满 15 分钟，其他人全部 409。
         */
        $reserve = $this->targetExists($request, $rel, $companyId, $userId) ? null : 0.0;
        // 流水线开工按预估冻结点数（product/45 S7）：几十张表单要跑几分钟，别做到一半被同时进来的别的动作把余额用光。
        // 只是「能占多少占多少」的软预占，不比原来多拦人 —— 点数不够在目录确认卡上就提示过了
        $soft = false;
        if ($minKey === 'pipeline' && $reserve === null && ($estimate = $this->pipelineEstimate($request, $companyId)) > $need) {
            [$reserve, $soft] = [$estimate, true];
        }
        try {
            $reservationId = $this->quota->admit($companyId, $need, $reserve, $actionKey, $userId, $scene, self::runKey($request, $actionKey), $soft)['reservation_id'] ?? null;
        } catch (QuotaException $e) {
            return response()->json($e->toResponse(), $e->status);
        }

        // 生成系统的流水线：同时运行的生成任务数（RATE）。同一个会话只占一个槽位，任务结束时 RunPipelineJob 还
        $slotSession = $minKey === 'pipeline' && $reserve !== 0.0 ? (int) $request->route('session', 0) : 0;
        $slotTaken = false;
        if ($slotSession > 0) {
            try {
                $slotTaken = $this->billing->acquireRun($companyId, $slotSession, $userId);
            } catch (\App\Support\Billing\BillingDenied $e) {
                $this->reservations->release($companyId, $reservationId);

                return $e->toResponse();
            }
        }
        $request->attributes->set(self::HELD, $reservationId);
        // 预检已过：本次请求内执行层不必再判（进行中不中断）
        $this->context->admit();

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->reservations->release($companyId, $reservationId);
            if ($slotTaken) {
                $this->billing->releaseRun($slotSession);
            }

            throw $e;
        }

        // 请求没成（权限不够、参数不对、对象不存在、内部错误）就立刻把预占还回去，不等 15 分钟过期。
        // 2xx（含 202 已受理、流式 200）说明动作真的开始了，预占留着等真实用量来冲。
        // 只撤本次请求自己放的那一笔（按预占 id）：同一个人上一次已受理的请求留下的预占不动（复核 R5-04）。
        if ($response->getStatusCode() >= 400 || $request->attributes->get(self::NO_CHARGE) === true) {
            $this->reservations->release($companyId, $reservationId);
            if ($slotTaken) {
                $this->billing->releaseRun($slotSession);
            }
        }

        return $response;
    }

    private function asksPublish(int $companyId, int $sessionId, string $text): bool
    {
        if ($sessionId <= 0 || trim($text) === '' || mb_strlen($text) > 80) {
            return false;
        }
        $session = \App\Models\AiGenSession::query()->where('company_id', $companyId)->find($sessionId);

        return $session !== null && PublishChat::asks($session, trim($text)) !== null;
    }

    /**
     * 点数模式：开工前按动作冻结点数（不够 402，原样给前端），失败全退、做成了结算（PointsGate）。
     * 搭系统照旧占一个同时运行的槽位。模型调用仍记 ai_usage_ledger、照旧交给 billing（只记成本，不限额）。
     */
    private function handlePoints(Request $request, Closure $next, string $rel, string $method, string $scene, ?string $minKey, int $companyId, int $userId): Response
    {
        $points = app(PointsGate::class);
        $actionKey = sha1($userId.'|'.$method.'|'.$request->decodedPath());
        $exists = $this->targetExists($request, $rel, $companyId, $userId);
        if ($exists && ($denied = $points->begin($request, $rel, $scene, $companyId, $userId, $actionKey)) !== null) {
            return $denied;
        }

        $slotSession = $minKey === 'pipeline' && $exists ? (int) $request->route('session', 0) : 0;
        $slotTaken = false;
        if ($slotSession > 0) {
            try {
                $slotTaken = $this->billing->acquireRun($companyId, $slotSession, $userId);
            } catch (\App\Support\Billing\BillingDenied $e) {
                $points->abort($request);

                return $e->toResponse();
            }
        }
        $this->context->admit();

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $points->abort($request);
            if ($slotTaken) {
                $this->billing->releaseRun($slotSession);
            }

            throw $e;
        }

        $noCharge = $request->attributes->get(self::NO_CHARGE) === true;
        if (($response->getStatusCode() >= 400 || $noCharge) && $slotTaken) {
            $this->billing->releaseRun($slotSession);
        }
        $points->afterResponse($request, $response, $noCharge);

        return $response;
    }

    /** 请求整个结束（流式回答推完）：点数模式下按这次真实调用结算问答类的冻结 */
    public function terminate(Request $request, Response $response): void
    {
        if (PointsGate::enabled()) {
            app(PointsGate::class)->terminate($request, $response);
        } elseif ($request->attributes->get(self::REPLAY) === true) {
            // 流式问数推完才知道只是还原（两个请求几乎同时到）：没开工，这次的预占马上还，不等 15 分钟过期
            $this->reservations->release((int) $request->headers->get('X-Company-Id', 0), $request->attributes->get(self::HELD));
        }
    }

    /**
     * 这一次运行的标识，用作 billing 预留的幂等键（复核 P1-5）：每个请求一个新的；
     * 客户端带了 Idempotency-Key / X-Request-Id（同一次运行的重试会带同一个值）时由它算出，重试沿用同一笔预留。
     * 不能用 actionKey 或时间桶：那样同一个人隔一会儿再跑一次会拿到已经提交 / 释放的旧预留，跳过 billing 的余额检查。
     */
    private static function runKey(Request $request, string $actionKey): string
    {
        $client = trim((string) ($request->headers->get('Idempotency-Key') ?? $request->headers->get('X-Request-Id') ?? ''));
        if ($client !== '' && strlen($client) <= 200) {
            return 'req:'.sha1($actionKey.'|'.$client);
        }

        return 'run:'.Str::ulid();
    }

    /** 这个会话还没生成字段时，从确认目录到自检完的预计点数；算不出来是 0 */
    private function pipelineEstimate(Request $request, int $companyId): float
    {
        try {
            $session = AiGenSession::query()->where('company_id', $companyId)->whereKey((int) $request->route('session', 0))->first();
            if ($session === null) {
                return 0.0;
            }
            $blueprint = app(\App\Domain\Generation\Blueprint\BlueprintRepository::class)->latest($session);

            return $blueprint->forms() !== [] ? 0.0 : (float) app(\App\Billing\GenerationEstimate::class)->pointsFor(count($blueprint->formColumns()), $session);
        } catch (\Throwable) {
            return 0.0;
        }
    }

    private function isBlankSession(int $companyId, int $sessionId): bool
    {
        return AiGenSession::query()->where('company_id', $companyId)->whereKey($sessionId)
            ->where('mode', SessionMode::Studio->value)->where('intent_text', '')->exists();
    }

    /**
     * 目录从没出来过：还在需求确认，或者目录那一步没生成成功。这时说的话 StudioSender 开的是「理解需求 / 复核需求 / 规划目录」，不是改系统。
     * 目录出来过、后来被删空的不算，照旧按改系统。查不到按原来的算。
     */
    private function isBeforeOutline(int $companyId, int $sessionId): bool
    {
        try {
            $session = AiGenSession::query()->where('company_id', $companyId)->whereKey($sessionId)->where('mode', SessionMode::Studio->value)
                ->whereIn('stage', [Stage::Intent->value, Stage::Clarify->value, Stage::Outline->value])->first();

            if ($session === null || app(BlueprintRepository::class)->latest($session)->columns() !== []) {
                return false;
            }

            foreach (AiGenBlueprint::query()->where('session_id', $session->id)->orderBy('id')->lazy(20) as $old) {
                if (Blueprint::fromArray($old->blueprint_json)->columns() !== []) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 确认一条待执行操作时，只有「造演示数据」要调模型，按演示数据判额；其余（建规则、改名……）不花钱。
     * 查不到就当不花钱：真正的底线在执行层（QuotaGuard）。
     *
     * @return array{0:string,1:?string}|null
     */
    private function actionScene(Request $request, string $rel, int $companyId): ?array
    {
        if ($rel !== 'sessions/*/actions/*/confirm') {
            return null;
        }

        try {
            $kind = DB::table('ai_pending_actions')
                ->where('id', (int) $request->route('action', 0))
                ->where('session_id', (int) $request->route('session', 0))
                ->where('company_id', $companyId)
                ->where('status', 'pending')
                ->value('kind');
        } catch (\Throwable) {
            return null;
        }

        return $kind === 'demo_seed' ? [UsageContext::SCENE_DEMO, 'demo'] : null;
    }

    /**
     * 这次要动的对象在本企业是否存在。只认得几类路由参数；认不出的一律当作存在（照常预占，失败时靠上面的释放兜底）。
     */
    private function targetExists(Request $request, string $rel, int $companyId, int $userId): bool
    {
        $id = static fn (string $name): int => (int) $request->route($name, 0);

        try {
            return match (true) {
                str_starts_with($rel, 'tools/*/') => AiTool::query()->where('company_id', $companyId)->whereKey($id('tool'))->exists(),
                str_starts_with($rel, 'sessions/*/') => AiGenSession::query()->where('company_id', $companyId)->whereKey($id('session'))->exists(),
                str_starts_with($rel, 'insight/sessions/*/') => AiInsightSession::query()->where('company_id', $companyId)->where('user_id', $userId)->whereKey($id('session'))->exists(),
                str_starts_with($rel, 'insight/reports/*/') => AiReport::query()->where('company_id', $companyId)->whereKey($id('report'))->exists(),
                default => true,
            };
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * 这条路由（模板 + 方法）是不是会花钱。
     *
     * @param  (callable(string): bool)|null  $flag  读请求体布尔入参；null = 把条件式路由当作会花钱（路由覆盖测试用）
     * @return array{0:string,1:?string}|null [scene, min_points 键]
     */
    public static function costly(string $rel, string $method, ?callable $flag = null): ?array
    {
        $method = strtoupper($method);

        if (isset(self::COSTLY_WHEN[$rel]) && $method === 'POST') {
            [$name, $scene, $minKey] = self::COSTLY_WHEN[$rel];

            return $flag === null || $flag($name) ? [$scene, $minKey] : null;
        }

        if ($method !== 'POST') {
            foreach (self::COSTLY_POST_ONLY as $pattern) {
                if (preg_match($pattern, $rel) === 1) {
                    return null;
                }
            }
        }

        foreach (self::COSTLY as [$pattern, $scene, $minKey]) {
            if (preg_match($pattern, $rel) === 1) {
                return [$scene, $minKey];
            }
        }

        return null;
    }

    /** 这条非 GET 路由是否在豁免名单里（路由覆盖测试用） */
    public static function free(string $rel): bool
    {
        foreach (self::FREE as $pattern) {
            if (preg_match($pattern, $rel) === 1) {
                return true;
            }
        }

        return false;
    }

    /** 超过频率上限返回 429，否则记一次并返回 null */
    private function rateLimited(int $companyId, int $userId): ?Response
    {
        $perUser = (int) config('deepseek.quota.rate.per_user_per_minute', 60);
        $perCompany = (int) config('deepseek.quota.rate.per_company_per_minute', 300);
        $keys = [];
        if ($perUser > 0) {
            $keys["ai_costly:u:{$companyId}:{$userId}"] = $perUser;
        }
        if ($perCompany > 0) {
            $keys["ai_costly:c:{$companyId}"] = $perCompany;
        }

        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retry = max(1, RateLimiter::availableIn($key));

                return response()->json([
                    'code' => 'AI_RATE_LIMITED',
                    'message' => 'AI 操作过于频繁，请稍后再试。',
                    'retry_after' => $retry,
                ], 429, ['Retry-After' => (string) $retry]);
            }
        }
        foreach (array_keys($keys) as $key) {
            RateLimiter::hit($key, 60);
        }

        return null;
    }

    private function sceneOf(string $rel): string
    {
        foreach (self::SCENE_BY_PREFIX as $prefix => $scene) {
            if ($rel === $prefix || str_starts_with($rel, $prefix.'/')) {
                return $scene;
            }
        }

        return UsageContext::SCENE_OTHER;
    }
}
