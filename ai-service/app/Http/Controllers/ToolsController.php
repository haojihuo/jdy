<?php

namespace App\Http\Controllers;

use App\Acl\AclService;
use App\Billing\ChargeScope;
use App\Billing\UsageContext;
use App\Domain\Generation\ExtWords;
use App\Extensions\Build\BuildService;
use App\Extensions\ExtException;
use App\Extensions\ExtName;
use App\Extensions\PhotoGuard;
use App\Extensions\Publisher;
use App\Extensions\SecretScanner;
use App\Extensions\TrialGate;
use App\Http\Concerns\ResolvesRequestContext;
use App\Jobs\RunToolBatchJob;
use App\Jobs\RunToolWorkflowJob;
use App\Models\AiTool;
use App\Models\AiToolBatch;
use App\Models\AiToolBatchItem;
use App\Models\AiToolRun;
use App\Models\AiToolRunStep;
use App\Models\AiToolVersion;
use App\Tools\Access\ColumnAccessProbe;
use App\Tools\Access\ExternalAiConsent;
use App\Tools\Capabilities\HazardApi;
use App\Tools\Capabilities\TencentOcr;
use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Definition\ToolLogic;
use App\Tools\Generation\ToolDrafter;
use App\Tools\Runtime\RunContext;
use App\Tools\Runtime\ToolBatchRunner;
use App\Tools\Runtime\ToolException;
use App\Tools\Runtime\ToolPrice;
use App\Tools\Runtime\ToolResult;
use App\Tools\Runtime\ToolRunner;
use App\Tools\Templates\TemplateRegistry;
use App\Tools\Workflow\Operand;
use App\Tools\Workflow\WorkflowNode;
use App\Tools\Workflow\WorkflowSpec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * AI 小工具。
 *
 * 搭建面（AI 权限 write）：模板库、建 / 改 / 删、发布、版本、测试台、上下架。
 * 使用面（任何登录成员）：列已发布工具、按绑定解析定义、运行、估算、反馈、自己的运行记录。
 * 运行时写回由前端完成；这里只核验「这个人在这个栏目可写」，并把结果与点数记进 ai_tool_runs。
 */
class ToolsController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly TemplateRegistry $templates,
        private readonly ToolRunner $runner,
        private readonly ToolBatchRunner $batchRunner,
        private readonly ToolDrafter $drafter,
        private readonly ColumnAccessProbe $columnAccess,
        private readonly TencentOcr $ocr,
        private readonly HazardApi $hazard,
        private readonly UsageContext $usage,
        private readonly ExternalAiConsent $consent,
        private readonly TrialGate $gate,
        private readonly Publisher $publisher,
    ) {}

    // ---------- 元数据 ----------

    public function templates(): JsonResponse
    {
        $list = $this->templates->summaries();
        // 证照模板随 OCR 密钥开放；身份证识别模板按合规口径始终不开放
        if (! $this->ocr->isConfigured()) {
            $list = array_values(array_filter($list, static fn (array $t): bool => ! ($t['needs_ocr'] ?? false)));
        }
        // 隐患识别模板随识别服务的地址和密钥开放
        if (! $this->hazard->isConfigured()) {
            $list = array_values(array_filter($list, static fn (array $t): bool => ($t['mode'] ?? '') !== 'hazard'));
        }
        $list = array_values(array_filter($list, static fn (array $t): bool => ($t['key'] ?? '') !== 'id_card'));

        return response()->json(['data' => $list, 'meta' => $this->meta()]);
    }

    // ---------- 外部 AI 授权（业务方案 §7.2，第三批） ----------

    /** 任何成员可读：前端据此在运行前提示「企业未授权」，超管看到的是可编辑面板 */
    public function consent(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->consent->get($this->companyId($request)),
            'meta' => $this->consentMeta($request),
        ]);
    }

    /** 同上，给内部服务读（X-Ai-Internal-Token）；只回授权本身，不回「谁能改」 */
    public function consentInternal(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->consent->get($this->companyId($request))]);
    }

    /** 只有企业超级管理员能改五项授权 */
    public function saveConsent(Request $request): JsonResponse
    {
        if (! $this->canGrantConsent($request)) {
            throw ToolException::forbidden('只有企业超级管理员可以修改外部 AI 授权');
        }
        $data = $request->validate([
            'allow_external_ai' => ['required', 'boolean'],
            'allow_images' => ['nullable', 'boolean'],
            'allow_files' => ['nullable', 'boolean'],
            'allow_personal_data' => ['nullable', 'boolean'],
            'providers' => ['nullable', 'array', 'max:10'],
            'providers.*' => ['string', 'max:32'],
            'terms_acknowledged' => ['nullable', 'boolean'],
        ]);

        try {
            $state = $this->consent->save($this->companyId($request), $this->userId($request), $data);
        } catch (ToolException $e) {
            return response()->json($e->toResponse(), $e->status);
        }

        return response()->json(['data' => $state, 'meta' => $this->consentMeta($request)]);
    }

    /** @return array<string, mixed> */
    private function consentMeta(Request $request): array
    {
        $providers = [];
        foreach ((array) config('tools.consent.providers', []) as $key => $label) {
            $providers[] = ['key' => (string) $key, 'label' => (string) $label];
        }

        return [
            'can_grant' => $this->canGrantConsent($request),
            'providers' => $providers,
            'terms' => array_map(ExtWords::of(...), array_values((array) config('tools.consent.terms', []))),
            'labels' => ExternalAiConsent::LABELS,
            'current_providers' => array_values(array_unique(array_filter([
                (string) config('tools.vision.main_provider', ''),
                (string) config('tools.vision.provider', ''),
                $this->ocr->isConfigured() ? 'tencent-ocr' : '',
                $this->hazard->isConfigured() ? HazardApi::PROVIDER : '',
            ]))),
        ];
    }

    /** 企业超管（AiAccessControl 算出的 permission_level）；ACL 关闭（测试）时按搭建权限放行 */
    private function canGrantConsent(Request $request): bool
    {
        $level = $request->attributes->get('ai_permission_level');
        if (! is_string($level)) {
            return ! (bool) config('atomic.acl_enabled', true);
        }

        return $level === 'super_admin';
    }

    public function meta(): array
    {
        $ocr = [];
        foreach (TencentOcr::TEMPLATES as $key => $t) {
            if ($key === 'id_card') {
                continue; // 身份证识别暂不开放（业务方案 §8）
            }
            $ocr[] = ['key' => $key, 'label' => $t['label'], 'outputs' => array_map(
                static fn (string $k, array $o): array => ['key' => $k, 'label' => $o[0], 'type' => $o[1]],
                array_keys($t['outputs']), $t['outputs'],
            )];
        }

        return [
            'param_types' => array_map(static fn (string $t): array => ['value' => $t, 'label' => ParamSpec::TYPE_LABELS[$t], 'output_ok' => ! in_array($t, ParamSpec::OUTPUT_FORBIDDEN, true)], ParamSpec::TYPES),
            'categories' => AiTool::CATEGORIES,
            'model_tiers' => ToolLogic::TIERS,
            'ocr_templates' => $ocr,
            'ocr_available' => $this->ocr->isConfigured(),
            'vision_available' => trim((string) config('tools.vision_model', '')) !== '',
            'vision_model' => trim((string) config('tools.vision_model', '')),
            'vision_provider' => (string) config('tools.vision.provider', ''),
            // G2：统一点数模式下按价目表（证照识别 / 隐患识别每次扣多少点）；非点数模式照旧读配置
            'ocr_points' => \App\Billing\ToolPointsEstimate::enabled() ? (float) app(\App\Billing\ToolPointsEstimate::class)->cost('ocr', 1) : (float) config('tools.ocr.points', 0.5),
            // 隐患识别：能不能用、一次几个点、固定的入参出参（搭建页据此只让改名称，不让加减项）
            'hazard_available' => $this->hazard->isConfigured(),
            'hazard_points' => \App\Billing\ToolPointsEstimate::enabled() ? (float) app(\App\Billing\ToolPointsEstimate::class)->cost('hazard', 1) : (float) config('tools.hazard.points', 5),
            // 工作流处理方式：节点种类、上限、条件 / 变量处理支持的算法（前端的选项以这里为准）
            'workflow' => [
                'node_types' => array_map(
                    static fn (string $t): array => ['value' => $t, 'label' => WorkflowNode::DEFAULT_NAMES[$t]],
                    WorkflowSpec::NODE_TYPES,
                ),
                'compare_ops' => array_map(
                    static fn (string $k, string $label): array => ['value' => $k, 'label' => $label, 'unary' => in_array($k, Operand::UNARY_OPS, true)],
                    array_keys(Operand::COMPARE_OPS), Operand::COMPARE_OPS,
                ),
                'assign_ops' => array_map(
                    static fn (string $k, string $label): array => ['value' => $k, 'label' => $label],
                    array_keys(Operand::ASSIGN_OPS), Operand::ASSIGN_OPS,
                ),
                'assign_types' => Operand::ASSIGN_TYPES,
                'limits' => [
                    'nodes' => WorkflowSpec::MAX_NODES, 'llm' => WorkflowSpec::MAX_LLM, 'branches' => WorkflowSpec::MAX_BRANCHES,
                    'assigns' => WorkflowSpec::MAX_ASSIGNS, 'sources' => WorkflowSpec::MAX_SOURCES,
                    'seconds' => (int) config('tools.workflow.max_seconds', 180),
                ],
                'async' => (bool) config('tools.workflow.async', true),
            ],
        ] + (ExtName::enabled() ? ['ext' => ExtName::meta()] : []);
    }

    // ---------- 列表 / 详情 ----------

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([AiTool::STATUS_DRAFT, AiTool::STATUS_PUBLISHED, AiTool::STATUS_DISABLED])],
            'category' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:64'],
            'include_drafts' => ['nullable', 'boolean'],
        ]);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        $builder = $this->canBuild($request);

        $query = AiTool::query()->where('company_id', $companyId)->orderByDesc('updated_at');
        if (! $builder || ! $request->boolean('include_drafts')) {
            $query->where('status', AiTool::STATUS_PUBLISHED);
        } elseif (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['category'])) {
            $query->where('category', $data['category']);
        }
        if (! empty($data['q'])) {
            $q = '%'.str_replace(['%', '_'], ['\%', '\_'], $data['q']).'%';
            $query->where(static fn ($w) => $w->where('name', 'like', $q)->orWhere('description', 'like', $q));
        }

        $models = $query->get()->filter(static fn (AiTool $t): bool => $builder || $t->visibleTo($userId))->values();
        // 搭建面的列表带上草稿：没发布过的工具卡片也要能写出输入 / 输出摘要和「有未发布的修改」。
        // 完整运行统计每个工具要查好几次库，列表只用一条分组查询带上正式运行次数，其余进搭建器（show）才取
        $withDraft = $builder && $request->boolean('include_drafts');
        $runCounts = $withDraft && $models->isNotEmpty()
            ? AiToolRun::query()
                ->whereIn('tool_id', $models->pluck('id')->all())
                ->where('kind', AiToolRun::KIND_RUN)
                ->selectRaw('tool_id, count(*) as c')
                ->groupBy('tool_id')
                ->pluck('c', 'tool_id')
            : collect();
        // 扩展中心：能不能发布、这个月用了几次，都一次查好
        $ext = ExtName::enabled();
        $trials = $ext ? $this->gate->states($models) : [];
        $usage = $ext ? $this->monthUsage($models->pluck('id')->all()) : [];
        $items = $models
            ->map(function (AiTool $t) use ($withDraft, $runCounts, $ext, $trials, $usage): array {
                $row = $this->present($t, $withDraft, false, $trials[$t->id] ?? null);
                if ($ext) {
                    $row['usage'] = ['forms' => null, 'steps' => null] + ($usage[$t->id] ?? ['month_runs' => 0, 'month_ok' => 0]);
                }
                if ($withDraft) {
                    $row['run_count'] = (int) ($runCounts[$t->id] ?? 0);
                }

                return $row;
            })
            ->all();

        $meta = ['can_build' => $builder, 'consent' => $this->consent->get($companyId), 'can_grant_consent' => $this->canGrantConsent($request)] + $this->meta();
        if ($builder) {
            // 按来源看采纳率：AI 生成 / 从表单反推 的工具好不好用（业务方案 §8 第三批成功标准）
            $meta['source_stats'] = $this->sourceStats($companyId);
        }

        return response()->json(['data' => $items, 'meta' => $meta]);
    }

    /**
     * 本月正式用了几次、成了几次（试跑不算）。
     *
     * @param  list<int>  $ids
     * @return array<int, array{month_runs: int, month_ok: int}>
     */
    private function monthUsage(array $ids): array
    {
        $out = [];
        $rows = AiToolRun::query()->whereIn('tool_id', $ids)->where('kind', '!=', AiToolRun::KIND_TEST)->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('tool_id, status, count(*) as c')->groupBy('tool_id', 'status')->toBase()->get();
        foreach ($rows as $r) {
            $row = $out[$r->tool_id] ?? ['month_runs' => 0, 'month_ok' => 0];
            $row['month_runs'] += (int) $r->c;
            $row['month_ok'] += $r->status === AiToolRun::STATUS_SUCCEEDED ? (int) $r->c : 0;
            $out[$r->tool_id] = $row;
        }

        return $out;
    }

    /** @return array<string, array{tools: int, runs: int, accept_rate: int|null}> */
    private function sourceStats(int $companyId): array
    {
        $out = [];
        $tools = AiTool::query()->where('company_id', $companyId)->get(['id', 'source']);
        foreach ($tools->groupBy('source') as $source => $group) {
            $ids = $group->pluck('id')->all();
            $base = AiToolRun::query()->whereIn('tool_id', $ids)->where('kind', AiToolRun::KIND_RUN);
            $judged = (clone $base)->whereNotNull('accepted')->count();
            $accepted = (clone $base)->where('accepted', true)->count();
            $out[(string) $source] = [
                'tools' => count($ids),
                'runs' => (clone $base)->count(),
                'accept_rate' => $judged > 0 ? (int) round($accepted / $judged * 100) : null,
            ];
        }

        return $out;
    }

    public function show(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        $builder = $this->canBuild($request);
        if (! $builder && ! ($model->isPublished() && $model->visibleTo($this->userId($request)))) {
            throw ToolException::notFound();
        }

        return response()->json(['data' => $this->hideMarketLogic($model, $this->present($model, $builder))]);
    }

    /**
     * 市场来源工具（MS2 安全项）：提示词 / 工作流 / 示例 / 知识是卖家资产，客户只看入参出参，不能照抄重建。
     * show 与 restore（MKI：恢复历史版本到草稿后回包也带 draft）共用。
     */
    private function hideMarketLogic(AiTool $model, array $data): array
    {
        if (\App\Market\MarketToolMeta::isMarket($model)) {
            $data['definition'] = is_array($data['definition'] ?? null) ? ['logic' => ['mode' => $data['mode'] ?? 'prompt']] + $data['definition'] : null;
            unset($data['draft']);
            $data['prompt_hidden'] = true;
        }

        return $data;
    }

    // ---------- 搭建 ----------

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            'icon' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', Rule::in(AiTool::CATEGORIES)],
            'visibility' => ['nullable', Rule::in([AiTool::VISIBILITY_PRIVATE, AiTool::VISIBILITY_COMPANY])],
            'template_key' => ['nullable', 'string', 'max:64'],
            'definition' => ['nullable', 'array'],
            // 建完直接发布（从模板一键启用）
            'publish' => ['nullable', 'boolean'],
            // 来源：AI 生成（ai）/ 从表单反推（form）—— 采纳率按来源分开统计
            'source' => ['nullable', Rule::in([AiTool::SOURCE_CUSTOM, AiTool::SOURCE_AI, AiTool::SOURCE_FORM])],
        ]);
        // 扩展中心：没试过的不能发布，新建时一起发布也不行，什么都不建
        if (ExtName::enabled() && $request->boolean('publish')) {
            throw ExtException::trialRequired();
        }
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);

        $template = null;
        if (! empty($data['template_key'])) {
            if ($data['template_key'] === 'id_card') {
                return response()->json(['code' => 'TOOL_TEMPLATE_FORBIDDEN', 'message' => '身份证识别模板暂不开放'], 422);
            }
            $template = $this->templates->get($data['template_key']);
            if ($template === null) {
                return response()->json(['code' => 'TOOL_TEMPLATE_NOT_FOUND', 'message' => '模板不存在'], 404);
            }
            if (TemplateRegistry::needsOcr((array) $template['definition']) && ! $this->ocr->isConfigured()) {
                return response()->json(['code' => 'TOOL_OCR_UNAVAILABLE', 'message' => '证照识别服务未配置，暂不能从该模板创建'], 422);
            }
            if (($template['definition']['logic']['mode'] ?? '') === 'hazard' && ! $this->hazard->isConfigured()) {
                return response()->json(['code' => 'TOOL_HAZARD_UNAVAILABLE', 'message' => '隐患识别服务未配置，暂不能从该模板创建'], 422);
            }
        }
        $definition = $data['definition'] ?? $template['definition'] ?? ['inputs' => [], 'outputs' => [], 'logic' => ['mode' => 'prompt']];

        self::assertNoSecret($data);

        // 草稿允许不完整，但给了就先校验一遍把错误带回去（不阻止保存）
        $errors = $this->definitionErrors($definition);

        $model = DB::transaction(function () use ($data, $template, $definition, $companyId, $userId, $errors): AiTool {
            $tool = AiTool::query()->create([
                'company_id' => $companyId,
                'key' => $this->uniqueKey($companyId, $data['name'], $template['key'] ?? null),
                'name' => $data['name'],
                'description' => $data['description'] ?? ($template['description'] ?? ''),
                'icon' => $data['icon'] ?? ($template['icon'] ?? 'MagicStick'),
                'category' => $data['category'] ?? ($template['category'] ?? 'custom'),
                'visibility' => $data['visibility'] ?? AiTool::VISIBILITY_COMPANY,
                'status' => AiTool::STATUS_DRAFT,
                'version' => 0,
                'draft' => $definition,
                'source' => $template !== null ? AiTool::SOURCE_BUILTIN : ($data['source'] ?? AiTool::SOURCE_CUSTOM),
                'source_key' => $template['key'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            if (! empty($data['publish']) && $errors === []) {
                $this->doPublish($tool, $userId, $template !== null ? '从模板「'.$template['name'].'」创建' : '首次发布');
            }

            return $tool;
        });

        return response()->json(['data' => $this->present($model->refresh(), true), 'definition_errors' => $errors], 201);
    }

    public function update(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:64'],
            'category' => ['sometimes', Rule::in(AiTool::CATEGORIES)],
            'visibility' => ['sometimes', Rule::in([AiTool::VISIBILITY_PRIVATE, AiTool::VISIBILITY_COMPANY])],
            'definition' => ['sometimes', 'array'],
        ]);
        self::assertNoSecret($data, [$model->name, $model->description, $model->draft]);
        $errors = [];
        if (array_key_exists('definition', $data)) {
            $errors = $this->definitionErrors($data['definition']);
            $model->draft = $data['definition'];
            unset($data['definition']);
        }
        $model->fill($data);
        $model->updated_by = $this->userId($request);
        $model->save();

        return response()->json(['data' => $this->present($model, true), 'definition_errors' => $errors]);
    }

    public function destroy(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        DB::transaction(static function () use ($model): void {
            AiToolVersion::query()->where('tool_id', $model->id)->delete();
            $model->delete();
        });

        return response()->json(['data' => ['id' => $tool, 'deleted' => true]]);
    }

    public function publish(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        self::assertNoSecret($data);
        $errors = $this->definitionErrors((array) $model->draft);
        if ($errors !== []) {
            return response()->json(['code' => 'TOOL_DEFINITION_INVALID', 'message' => $errors[0], 'errors' => $errors], 422);
        }
        \App\Market\MarketToolPolicy::assertModuleOpen($model, $this->companyId($request)); // 所属功能没开通的不能发布
        if (ExtName::enabled()) {
            // 锁住这一行再核对试跑凭据，没有例外
            $this->publisher->publish($this->companyId($request), (int) $model->id, $this->userId($request), $data['note'] ?? null);
        } else {
            DB::transaction(fn () => $this->doPublish($model, $this->userId($request), $data['note'] ?? null));
        }

        return response()->json(['data' => $this->present($model->refresh(), true)]);
    }

    /** 人看过试跑结果：「都对」记下凭据，以后可以发布；「有不对的」什么都不记 */
    public function confirmTrial(Request $request, int $tool, int $run): JsonResponse
    {
        if (! ExtName::enabled()) {
            throw ExtException::disabled();
        }
        $model = $this->find($request, $tool);
        $data = $request->validate([
            'ok' => ['required', 'boolean'],
            'wrong_keys' => ['nullable', 'array', 'max:100'],
            'wrong_keys.*' => ['string', 'max:64'],
        ]);
        if (! AiToolRun::query()->where('company_id', $model->company_id)->where('tool_id', $model->id)->whereKey($run)->exists()) {
            throw ToolException::notFound('运行记录不存在');
        }
        if ($request->boolean('ok')) {
            $this->gate->confirm((int) $model->company_id, (int) $model->id, $run, $this->userId($request));
        } else {
            $this->gate->reject((int) $model->company_id, (int) $model->id, $run);
        }

        return response()->json(['data' => [
            'run_id' => $run, 'ok' => $request->boolean('ok'), 'wrong_keys' => array_values($data['wrong_keys'] ?? []), 'trial' => $this->gate->state($model),
        ]]);
    }

    /** 上 / 下架（企业内停用）。后续工具市场的上下架在 listing 字段上扩展，这里先留口 */
    public function setStatus(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        $data = $request->validate(['status' => ['required', Rule::in([AiTool::STATUS_PUBLISHED, AiTool::STATUS_DISABLED])]]);
        if ($data['status'] === AiTool::STATUS_PUBLISHED && $model->version <= 0) {
            return response()->json(['code' => 'TOOL_NOT_PUBLISHED', 'message' => '还没有发布过版本，请先发布'], 409);
        }
        if ($data['status'] === AiTool::STATUS_PUBLISHED) {
            \App\Market\MarketToolPolicy::assertModuleOpen($model, $this->companyId($request)); // 停用随时可以，启用要看功能开通没有
        }
        if (\App\Market\MarketToolMeta::isMarket($model)) {
            $model = app(\App\Market\ToolPorter::class)->setCompanyStatus($model, $data['status'], $this->userId($request));
        } else {
            $model->status = $data['status'];
            $model->updated_by = $this->userId($request);
            $model->save();
        }

        return response()->json(['data' => $this->present($model, true)]);
    }

    public function versions(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        $items = $model->versions()->get(['id', 'version', 'note', 'published_by', 'published_at'])->map(static fn (AiToolVersion $v): array => [
            'version' => (int) $v->version, 'note' => $v->note, 'published_by' => $v->published_by, 'published_at' => $v->published_at?->toDateTimeString(),
        ])->all();

        return response()->json(['data' => $items]);
    }

    public function version(Request $request, int $tool, int $version): JsonResponse
    {
        $model = $this->find($request, $tool);
        $row = $model->versions()->where('version', $version)->first();
        if ($row === null) {
            throw ToolException::notFound('版本不存在');
        }

        $definition = $row->definition;
        // 市场来源工具：历史版本同样不返回提示词等逻辑（同 show）
        if (\App\Market\MarketToolMeta::isMarket($model) && is_array($definition)) {
            $definition = ['logic' => ['mode' => $definition['logic']['mode'] ?? 'prompt']] + $definition;
        }

        return response()->json(['data' => ['version' => (int) $row->version, 'note' => $row->note, 'definition' => $definition, 'published_at' => $row->published_at?->toDateTimeString()]
            + (\App\Market\MarketToolMeta::isMarket($model) ? ['prompt_hidden' => true] : [])]);
    }

    /** 恢复某个历史版本到草稿 */
    public function restore(Request $request, int $tool, int $version): JsonResponse
    {
        $model = $this->find($request, $tool);
        $definition = AiToolVersion::definitionOf($model->id, $version);
        if ($definition === null) {
            throw ToolException::notFound('版本不存在');
        }
        $model->draft = $definition;
        $model->updated_by = $this->userId($request);
        $model->save();

        return response()->json(['data' => $this->hideMarketLogic($model, $this->present($model, true))]);
    }

    /**
     * 测试台：用草稿跑一次（kind=test，照常计点）。
     *
     * 工作流方式另外支持只试运行一个节点：带 node_id，上游节点的变量值放在 vars（节点 id → 变量名 → 值）里，
     * 这时 inputs 可以不全（只需要这个节点直接用到的那几项）。走同一个地址是因为额度检查按这个地址配的。
     */
    public function test(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        $data = $request->validate([
            // 只试一个节点时，这个节点可能一项工具输入都用不到
            'inputs' => [$request->filled('node_id') ? 'present' : 'required', 'array'],
            'dynamic_outputs' => ['nullable', 'array'],
            'node_id' => ['nullable', 'string', 'max:32'],
            'vars' => ['nullable', 'array'],
        ]);
        self::assertNoSecret(['inputs' => $data['inputs'], 'vars' => $data['vars'] ?? [], 'dynamic_outputs' => $data['dynamic_outputs'] ?? []]);
        $def = $this->definitionOrFail((array) $model->draft, $data['dynamic_outputs'] ?? null);
        $nodeId = trim((string) ($data['node_id'] ?? ''));
        $ctx = new RunContext($this->companyId($request), $this->userId($request), AiToolRun::KIND_TEST, ['trigger' => $nodeId !== '' ? 'node_test' : 'test']
            // 指纹只由后台按现在的草稿算；只试了一部分的不给
            + TrialGate::context($model, $nodeId !== '' || (! empty($data['dynamic_outputs']) && ! $def->dynamicOutputs)));

        return $this->runAndRespond($model, 0, $def, $data['inputs'], $ctx, $nodeId !== '' ? $nodeId : null, (array) ($data['vars'] ?? []));
    }

    /**
     * AI 生成一份小工具定义（不落库）。
     *
     * POST /tools/draft { brief, sample_images?[], name?, category?, inputs_hint?, outputs_hint? }
     * 返回 { tool{name,description,icon,category}, definition, summary, repaired, model }，前端拿去打开搭建器让人改完再保存。
     * 模型消耗记在 ai_usage_ledger（scene=tool, ref_type=tool_draft）。
     */
    public function draft(Request $request): JsonResponse
    {
        $data = $request->validate([
            'brief' => ['required', 'string', 'min:4', 'max:2000'],
            'sample_images' => ['nullable', 'array', 'max:3'],
            'sample_images.*' => ['string', 'max:2048'],
            'name' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', Rule::in(AiTool::CATEGORIES)],
            'inputs_hint' => ['nullable', 'string', 'max:500'],
            'outputs_hint' => ['nullable', 'string', 'max:500'],
            // 从表单反推（第三批）：出参必须且只能是这些字段；input_kind 决定入参是图 / 文字 / 两者
            'form_fields' => ['nullable', 'array', 'max:40'],
            'form_fields.*.key' => ['nullable', 'string', 'max:32'],
            'form_fields.*.label' => ['required_with:form_fields', 'string', 'max:40'],
            'form_fields.*.type' => ['required_with:form_fields', Rule::in(ParamSpec::TYPES)],
            'form_fields.*.enum' => ['nullable', 'array', 'max:60'],
            'form_fields.*.enum.*' => ['string', 'max:64'],
            'form_fields.*.description' => ['nullable', 'string', 'max:200'],
            'form_fields.*.item' => ['nullable', 'array', 'max:30'],
            'form_fields.*.target_field_id' => ['nullable', 'string', 'max:64'],
            'input_kind' => ['nullable', Rule::in(['image', 'text', 'both'])],
            'form_name' => ['nullable', 'string', 'max:100'],
        ]);
        $this->usage->tag(UsageContext::SCENE_TOOL, 'tool_draft', null);
        $images = array_values($data['sample_images'] ?? []);

        return $this->drafted([$data['brief'], $data['name'] ?? '', $data['inputs_hint'] ?? '', $data['outputs_hint'] ?? '', $data['form_name'] ?? '', $data['form_fields'] ?? []], $images, function () use ($request, $data, $images): array {
            $this->consent->assertDraftAllowed(
                $this->companyId($request),
                $images !== [],
                $images !== [] ? (string) config('tools.vision.provider', '') : (string) config('tools.vision.main_provider', ''),
            );

            return $this->drafter->draft(
                $data['brief'],
                $images,
                [
                    'name' => $data['name'] ?? '', 'category' => $data['category'] ?? '',
                    'inputs_hint' => $data['inputs_hint'] ?? '', 'outputs_hint' => $data['outputs_hint'] ?? '',
                    'form_fields' => array_values($data['form_fields'] ?? []), 'input_kind' => $data['input_kind'] ?? '',
                    'form_name' => $data['form_name'] ?? '',
                ],
            );
        });
    }

    /**
     * 让模型起草 / 修改的公共外壳。总开关开着时：话里有密钥的不发出去；没做成的不扣点，并且说清楚。
     *
     * @param  list<mixed>  $said  打的字
     * @param  list<string>  $images  样例图地址
     */
    private function drafted(array $said, array $images, \Closure $work): JsonResponse
    {
        try {
            if (ExtName::enabled()) {
                $words = array_filter(\Illuminate\Support\Arr::flatten($said), 'is_string');
                if (PhotoGuard::anyIn($images) || SecretScanner::hitAny([$said, $images], true) || array_filter($words, SecretScanner::inWords(...)) !== []) {
                    throw ExtException::secret();
                }
            }

            return response()->json(['data' => ChargeScope::guard($work)]);
        } catch (ToolException $e) {
            $plain = ExtName::enabled() && ! $e instanceof ExtException ? ['message' => BuildService::plain($e), 'charged' => false] : [];

            return response()->json($plain + $e->toResponse(), $e->status);
        }
    }

    /**
     * 总开关开着时：手工填、手工改的内容里有像密钥的就不收，说清楚是哪一栏。
     * $old = 库里原来的：一模一样的不查，免得老工具改个名字都存不了。
     *
     * @param  array<string, mixed>  $new
     */
    private static function assertNoSecret(array $new, mixed $old = null): void
    {
        if (! ExtName::enabled()) {
            return;
        }
        $had = array_flip(array_filter(\Illuminate\Support\Arr::flatten([$old]), 'is_string'));
        foreach (\Illuminate\Support\Arr::dot($new) as $path => $v) {
            // 节点编号、变量名这类短标识只认一看就是密钥的写法
            $id = is_string($v) && preg_match('/^[a-z][a-z0-9_]{0,31}(?:\.[a-z][a-z0-9_]{0,31})?$/', $v) === 1;
            // 试跑内容里有照片地址，按照片查；名字、说明这些是打的字
            $try = preg_match('/^(?:inputs|vars)\./', (string) $path) === 1;
            $bad = is_string($v) && ! isset($had[$v]) && ($id ? SecretScanner::known($v) : ($try ? PhotoGuard::badUrl($v) || SecretScanner::hitInput($v) : SecretScanner::inWords($v)));
            // 键名：带上值一起看（"password": "xxx"）
            $key = (string) preg_replace('/^.*\./', '', (string) $path);
            if ($bad || SecretScanner::hit($key) || (is_string($v) && ! isset($had[$v]) && $v !== '' && SecretScanner::mentions($key) && SecretScanner::bare($v))) {
                throw ExtException::secretIn(self::fieldName((string) $path));
            }
        }
    }

    private static function fieldName(string $path): string
    {
        return match (true) {
            $path === 'name' => '名称',
            $path === 'description' => '说明',
            $path === 'note' => '发布说明',
            str_starts_with($path, 'inputs.') || str_starts_with($path, 'vars.') => '试跑内容',
            str_starts_with($path, 'definition.inputs') => '要填的内容',
            str_starts_with($path, 'definition.outputs') => '要读出的内容',
            preg_match('/^definition\.logic\.(?:nodes|edges)\b/', $path) === 1 => '工作流步骤',
            str_starts_with($path, 'definition.logic.examples') => '例子',
            str_starts_with($path, 'definition.logic') => '任务说明',
            default => '填的内容',
        };
    }

    /**
     * 对话式增量修改：按一句话改现有草稿，返回新定义 + 变更清单。不落库——前端预览后再 PUT 保存。
     *
     * POST /tools/{tool}/refine { instruction, definition? }  definition 不传就用库里的草稿（前端未保存的改动要自己带上）
     */
    public function refine(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        $data = $request->validate([
            'instruction' => ['required', 'string', 'min:1', 'max:2000'],
            'definition' => ['nullable', 'array'],
        ]);
        $current = is_array($data['definition'] ?? null) ? $data['definition'] : (array) $model->draft;
        // 对话修改现在只会改单步处理的定义；让它改工作流会把节点和连线改坏，先不放开（工作流方案 §6 第二步）
        if (($current['logic']['mode'] ?? 'prompt') === 'workflow') {
            return response()->json(['code' => 'TOOL_REFINE_UNSUPPORTED', 'message' => \App\Extensions\Wording::of('工作流方式的工具暂时不能用对话修改，请在画布上直接调整节点')], 422);
        }
        // 隐患识别调的是专用接口，输入输出固定、没有提示词，没有可以让模型改的东西
        if (($current['logic']['mode'] ?? 'prompt') === 'hazard') {
            return response()->json(['code' => 'TOOL_REFINE_UNSUPPORTED', 'message' => '隐患识别的输入输出是固定的，不能用对话修改'], 422);
        }
        $this->usage->tag(UsageContext::SCENE_TOOL, 'tool_draft', $model->id);

        return $this->drafted([$data['instruction'], $current, (string) $model->name, (string) $model->description], [], function () use ($request, $model, $current, $data): array {
            $this->consent->assertDraftAllowed($this->companyId($request), false, (string) config('tools.vision.main_provider', ''));

            return $this->drafter->refine($current, ['name' => $model->name, 'description' => $model->description], $data['instruction']);
        });
    }

    // ---------- 使用 ----------

    /** 填表侧按绑定批量取定义（已发布版本；version 不传 = 当前版本） */
    public function resolve(Request $request): JsonResponse
    {
        $data = $request->validate([
            'refs' => ['required', 'array', 'max:50'],
            'refs.*.tool_id' => ['required', 'integer', 'min:1'],
            'refs.*.version' => ['nullable', 'integer', 'min:0'],
        ]);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['tool_id'], $data['refs'])));
        $tools = AiTool::query()->where('company_id', $companyId)->whereIn('id', $ids)->get()->keyBy('id');

        $out = [];
        foreach ($data['refs'] as $ref) {
            $id = (int) $ref['tool_id'];
            /** @var AiTool|null $t */
            $t = $tools->get($id);
            $item = ['tool_id' => $id, 'available' => false, 'reason' => null, 'tool' => null, 'version' => null, 'definition' => null];
            if ($t === null) {
                $item['reason'] = 'not_found';
            } elseif (! $t->visibleTo($userId)) {
                $item['reason'] = 'not_visible';
            } elseif (! $t->isPublished()) {
                $item['reason'] = $t->status === AiTool::STATUS_DISABLED ? 'disabled' : 'not_published';
                $item['tool'] = $this->present($t, false);
            } else {
                $wanted = (int) ($ref['version'] ?? 0) ?: (int) $t->version;
                $definition = AiToolVersion::definitionOf($t->id, $wanted) ?? AiToolVersion::definitionOf($t->id, (int) $t->version);
                $item['available'] = $definition !== null;
                $item['reason'] = $definition === null ? 'version_missing' : null;
                $item['tool'] = $this->present($t, false);
                $item['version'] = $definition === null ? null : ($wanted !== (int) $t->version && AiToolVersion::definitionOf($t->id, $wanted) !== null ? $wanted : (int) $t->version);
                $item['current_version'] = (int) $t->version;
                $item['definition'] = $definition;
                if ($definition !== null && ExtName::enabled()) {
                    $item['price'] = $this->price($definition);
                }
            }
            $out[] = $item;
        }

        return response()->json(['data' => $out, 'meta' => $this->meta()]);
    }

    /** 填表按钮旁写的点数 @return array{points: float|null, text: string} */
    private function price(array $definition): array
    {
        try {
            return ToolPrice::of(ToolDefinition::fromArray($definition));
        } catch (ToolDefinitionException) {
            return ['points' => null, 'text' => '按用量扣点'];
        }
    }

    public function estimate(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool, false);
        $data = $request->validate([
            'inputs' => ['required', 'array'],
            'version' => ['nullable', 'integer', 'min:0'],
            'dynamic_outputs' => ['nullable', 'array'],
        ]);
        [, $def] = $this->publishedDefinition($model, (int) ($data['version'] ?? 0), $data['dynamic_outputs'] ?? null);

        try {
            return response()->json(['data' => $this->runner->estimate($def, $data['inputs'])]);
        } catch (ToolException $e) {
            return response()->json($e->toResponse(), $e->status);
        }
    }

    /**
     * 列表批量估算：先算总点数再让人确认。
     * POST /tools/{id}/batch/estimate { items:[{record_id?, inputs}], version? }
     */
    public function batchEstimate(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool, false);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.record_id' => ['nullable', 'string', 'max:128'],
            'items.*.inputs' => ['required', 'array'],
            'version' => ['nullable', 'integer', 'min:0'],
            'dynamic_outputs' => ['nullable', 'array'],
        ]);
        if (! $model->visibleTo($this->userId($request))) {
            throw ToolException::notFound();
        }
        [, $def] = $this->publishedDefinition($model, (int) ($data['version'] ?? 0), $data['dynamic_outputs'] ?? null);

        return response()->json(['data' => $this->batchRunner->estimate($def, $data['items'])]);
    }

    /**
     * 开一批：落库 + 丢进队列。前端轮询 GET /tools/batches/{id}。
     * POST /tools/{id}/batch { items:[{record_id?, inputs}], version?, context? }
     */
    public function batchStart(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool, false);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.record_id' => ['nullable', 'string', 'max:128'],
            'items.*.inputs' => ['required', 'array'],
            'version' => ['nullable', 'integer', 'min:0'],
            'dynamic_outputs' => ['nullable', 'array'],
            'context' => ['nullable', 'array'],
        ]);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        if (! $model->visibleTo($userId)) {
            throw ToolException::notFound();
        }
        [$version, $def] = $this->publishedDefinition($model, (int) ($data['version'] ?? 0), $data['dynamic_outputs'] ?? null);
        $context = is_array($request->input('context')) ? $request->input('context') : [];

        $systemKey = trim((string) ($context['system_key'] ?? ''));
        $columnKey = trim((string) ($context['column_key'] ?? ''));
        if ($systemKey !== '' && $columnKey !== '') {
            $access = $this->columnAccess->canWrite($companyId, $userId, $systemKey, $columnKey);
            if (! $access['can_write']) {
                return response()->json(['code' => 'TOOL_FORBIDDEN', 'message' => '你对这个表单没有填写 / 修改权限，不能批量运行', 'reason' => $access['reason']], 403);
            }
        }

        try {
            $create = fn (array $items): AiToolBatch => $this->batchRunner->create($model, $version, $def, $companyId, $userId, $items, $context);
            // 地址不对的几条：不存原地址，建好就标成没做成，其余照常跑。关着时 $bad 总是空的
            $bad = array_keys(array_filter($data['items'], static fn (array $row): bool => PhotoGuard::bad($def, $row['inputs'])));
            $batch = $bad === [] ? $create($data['items']) : DB::transaction(static function () use ($create, $data, $bad): AiToolBatch {
                $items = $data['items'];
                foreach ($bad as $i) {
                    $items[$i]['inputs'] = [];
                }
                $batch = $create($items);
                $n = $batch->items()->whereIn('seq', $bad)->update(['status' => AiToolBatchItem::STATUS_FAILED, 'error' => PhotoGuard::SAY]);
                $batch->fill(['done' => $n, 'failed_count' => $n])->save();

                return $batch->load('items');
            });
        } catch (ToolException $e) {
            return response()->json($e->toResponse(), $e->status);
        }

        RunToolBatchJob::dispatch((int) $batch->id);

        return response()->json(['data' => $this->batchRunner->present($batch)], 202);
    }

    public function showBatch(Request $request, int $batch): JsonResponse
    {
        $model = AiToolBatch::query()->find($batch);
        if ($model === null || (int) $model->company_id !== $this->companyId($request)) {
            throw ToolException::notFound('批次不存在');
        }
        if (! $this->canBuild($request) && (int) $model->user_id !== $this->userId($request)) {
            throw ToolException::forbidden('只能查看自己发起的批量任务');
        }
        $model->load('items');

        return response()->json(['data' => $this->batchRunner->present($model)]);
    }

    public function cancelBatch(Request $request, int $batch): JsonResponse
    {
        $model = AiToolBatch::query()->find($batch);
        if ($model === null || (int) $model->company_id !== $this->companyId($request)) {
            throw ToolException::notFound('批次不存在');
        }
        if ((int) $model->user_id !== $this->userId($request) && ! $this->canBuild($request)) {
            throw ToolException::forbidden('只能取消自己发起的批量任务');
        }
        if (in_array($model->status, [AiToolBatch::STATUS_SUCCEEDED, AiToolBatch::STATUS_FAILED, AiToolBatch::STATUS_CANCELLED], true)) {
            return response()->json(['data' => $this->batchRunner->present($model->load('items'))]);
        }
        $model->status = AiToolBatch::STATUS_CANCELLED;
        $model->finished_at = now();
        $model->save();

        return response()->json(['data' => $this->batchRunner->present($model->load('items'))]);
    }

    public function run(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool, false);
        $data = $request->validate([
            'inputs' => ['required', 'array'],
            'version' => ['nullable', 'integer', 'min:0'],
            'dynamic_outputs' => ['nullable', 'array'],
            'context' => ['nullable', 'array'],
            'context.system_key' => ['nullable', 'string', 'max:128'],
            'context.column_key' => ['nullable', 'string', 'max:128'],
        ]);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        // validate() 只回传有规则的嵌套键，上下文里的 column_name / form_name 等要从原始输入拿
        $context = is_array($request->input('context')) ? $request->input('context') : [];

        if (! $model->visibleTo($userId)) {
            throw ToolException::notFound();
        }
        [$version, $def] = $this->publishedDefinition($model, (int) ($data['version'] ?? 0), $data['dynamic_outputs'] ?? null);

        // 栏目写权限：带了栏目上下文才查；没带（测试 / 工作台直跑）按成员本身放行
        $systemKey = trim((string) ($context['system_key'] ?? ''));
        $columnKey = trim((string) ($context['column_key'] ?? ''));
        if ($systemKey !== '' && $columnKey !== '') {
            $access = $this->columnAccess->canWrite($companyId, $userId, $systemKey, $columnKey);
            if (! $access['can_write']) {
                return response()->json(['code' => 'TOOL_FORBIDDEN', 'message' => '你对这个表单没有填写 / 修改权限，不能使用 AI 填充', 'reason' => $access['reason']], 403);
            }
        }

        if (PhotoGuard::bad($def, $data['inputs'])) {
            throw ExtException::invalid(PhotoGuard::SAY.'，请重新上传照片再试');
        }

        $ctx = new RunContext($companyId, $userId, AiToolRun::KIND_RUN, $context);

        return $this->runAndRespond($model, $version, $def, $data['inputs'], $ctx);
    }

    public function runs(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool, false);
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'kind' => ['nullable', Rule::in([AiToolRun::KIND_TEST, AiToolRun::KIND_RUN, AiToolRun::KIND_BATCH])],
        ]);
        $query = AiToolRun::query()->where('tool_id', $model->id)->where('company_id', $model->company_id);
        if (! $this->canBuild($request)) {
            $query->where('user_id', $this->userId($request));
        }
        if (! empty($data['kind'])) {
            $query->where('kind', $data['kind']);
        }
        $p = $query->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20), ['*'], 'page', (int) ($data['page'] ?? 1));

        return response()->json([
            'data' => $p->getCollection()->map(fn (AiToolRun $r): array => $this->presentRun($r))->values()->all(),
            'meta' => ['current_page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total(), 'stats' => $this->stats($model)],
        ]);
    }

    /**
     * 一条运行记录。工作流方式另带 steps（每个节点的执行记录，运行中也有，前端据此画进度）；
     * 跑完后带 result——和同步运行接口返回的结构一模一样，前端轮询到它就当作运行接口的返回值用。
     */
    public function showRun(Request $request, int $run): JsonResponse
    {
        $row = $this->findRun($request, $run);

        // worker 挂了或被重启：排队 / 运行了很久还没结果的，按失败收尾，免得前端一直转
        $stale = max(60, (int) config('tools.workflow.stale_seconds', 600));
        if ($row->isPending() && $row->created_at !== null && $row->created_at->lt(now()->subSeconds($stale))) {
            $row->fill([
                'status' => AiToolRun::STATUS_FAILED,
                'error' => '运行超时没有完成，请重试',
                'error_code' => 'TOOL_TIMEOUT',
                'points' => $row->ledgerPoints(),
            ])->save();
        }

        $out = $this->presentRun($row);
        if ($row->mode === 'workflow') {
            $out['steps'] = AiToolRunStep::listFor((int) $row->id);
        }
        if ($row->status === AiToolRun::STATUS_SUCCEEDED) {
            $judgement = array_values(array_filter((array) ($row->outputs['judgement'] ?? []), 'is_string'));
            $result = ToolResult::fromRun($row);
            $map = [];
            foreach (array_keys($result->outputs) as $key) {
                $map[$key] = in_array($key, $judgement, true);
            }
            $out['result'] = $result->toArray() + [
                'tool_id' => (int) $row->tool_id,
                'tool_version' => (int) $row->tool_version,
                'judgement' => (object) $map,
                'must_confirm' => $judgement !== [],
            ];
        }

        return response()->json(['data' => $out]);
    }

    /** 用户在对照卡上「采用 / 放弃」以及改了哪些字段 —— 准确率的唯一数据来源 */
    public function feedback(Request $request, int $run): JsonResponse
    {
        $row = $this->findRun($request, $run);
        $data = $request->validate([
            'accepted' => ['required', 'boolean'],
            'edited_keys' => ['nullable', 'array', 'max:100'],
            'edited_keys.*' => ['string', 'max:64'],
            'applied_keys' => ['nullable', 'array', 'max:100'],
            'applied_keys.*' => ['string', 'max:64'],
            // 用户是否在对照卡上逐项看过（false = 「直接写入」路径）
            'confirmed' => ['nullable', 'boolean'],
        ]);
        if ((int) $row->user_id !== $this->userId($request) && ! $this->canBuild($request)) {
            throw ToolException::forbidden('只能反馈自己的运行结果');
        }
        self::assertNoSecret($data);
        $outputs = is_array($row->outputs) ? $row->outputs : [];
        $applied = array_values($data['applied_keys'] ?? []);

        // 判断类「禁止自动写入」的服务端拦截（业务方案 §4.3）：没经人确认就把判断类出参写进表单 → 拒绝记录
        $judgement = array_values(array_filter((array) ($outputs['judgement'] ?? []), 'is_string'));
        $confirmed = array_key_exists('confirmed', $data) ? (bool) $data['confirmed'] : true;
        $blocked = array_values(array_intersect($applied, $judgement));
        if (! $confirmed && $blocked !== []) {
            return response()->json([
                'code' => 'TOOL_JUDGEMENT_UNCONFIRMED',
                'message' => '判断类结果（'.implode('、', $blocked).'）必须经人工在对照卡上确认后才能写入',
                'blocked_keys' => $blocked,
            ], 422);
        }

        $outputs['feedback'] = [
            'edited_keys' => array_values($data['edited_keys'] ?? []),
            'applied_keys' => $applied,
            'confirmed' => $confirmed,
            'at' => now()->toDateTimeString(),
        ];
        $row->accepted = (bool) $data['accepted'];
        $row->outputs = $outputs;
        $row->save();

        return response()->json(['data' => $this->presentRun($row)]);
    }

    // ---------- 内部 ----------

    /**
     * @param  string|null  $onlyNode  工作流：只试运行这一个节点
     * @param  array<string, mixed>  $seed  试运行时上游节点的变量值
     */
    private function runAndRespond(AiTool $model, int $version, ToolDefinition $def, array $inputs, RunContext $ctx, ?string $onlyNode = null, array $seed = []): JsonResponse
    {
        $extra = [
            'tool_id' => $model->id,
            'tool_version' => $version,
            'judgement' => $def->judgementMap(),
            'must_confirm' => $def->hasJudgementOutput(),
        ];
        try {
            // 外部 AI 授权后启用：数据送出去之前核五项（业务方案 §7.2）。工作流核所有节点用到的服务商的并集
            $this->consent->assertAllowed($ctx->companyId, $def, $this->runner->providersFor($def, $inputs));

            // 工作流一次要跑好几步，同步等会撞网关的超时：先受理、丢进队列，前端拿 run_id 轮询 GET /tools/runs/{id}
            // 隐患识别一次要等几十秒，同样走队列（任务本身不分处理方式，拿着运行记录调 ToolRunner）
            $async = match ($def->logic->mode) {
                'workflow' => (bool) config('tools.workflow.async', true),
                'hazard' => (bool) config('tools.hazard.async', true),
                default => false,
            };
            if ($async) {
                $run = $this->runner->queue($model, $version, $def, $inputs, $ctx, $onlyNode);
                // toArray 里空的配置是对象（存成 JSON 时要是 {} 不是 []），任务里要重新解析，先过一遍 JSON 变回纯数组
                $definition = json_decode((string) json_encode($def->toArray(), JSON_UNESCAPED_UNICODE), true);
                RunToolWorkflowJob::dispatch((int) $run->id, $definition, $inputs, $ctx->form, $onlyNode, $seed)
                    ->onQueue((string) config('tools.workflow.queue', 'ai-tools'));
                $run->refresh();

                return response()->json(['data' => [
                    'run_id' => (int) $run->id,
                    'async' => true,
                    'status' => $run->status,
                    'steps_total' => (int) $run->steps_total,
                ] + $extra], 202);
            }

            $result = $this->runner->run($model, $version, $def, $inputs, $ctx, null, $onlyNode, $seed);
        } catch (ToolException $e) {
            return response()->json($e->toResponse(), $e->status);
        }

        // judgement：哪些出参是判断类（L3/L4）—— 前端对照卡默认不勾、不允许直接写入；由定义决定，不由前端猜
        // must_confirm：含判断类出参时整次结果必须经对照卡，前端「直接写入」设置失效（服务端口径，feedback 再拦一次）
        return response()->json(['data' => $result->toArray() + $extra]);
    }

    /** @return array{0:int,1:ToolDefinition} */
    private function publishedDefinition(AiTool $model, int $wanted, ?array $dynamicOutputs): array
    {
        if ($model->status === AiTool::STATUS_DISABLED) {
            throw ToolException::notAvailable(\App\Extensions\Wording::of('这个工具已停用，请联系管理员'));
        }
        if (! $model->isPublished()) {
            throw ToolException::notAvailable(\App\Extensions\Wording::of('这个工具还没有发布'));
        }
        $version = $wanted > 0 && AiToolVersion::definitionOf($model->id, $wanted) !== null ? $wanted : (int) $model->version;
        $raw = AiToolVersion::definitionOf($model->id, $version);
        if ($raw === null) {
            throw ToolException::notAvailable(\App\Extensions\Wording::of('工具版本不存在'));
        }

        return [$version, $this->definitionOrFail($raw, $dynamicOutputs)];
    }

    /** 校验定义；dynamic_outputs 工具把挂载侧给的目标字段注入成出参 */
    private function definitionOrFail(array $raw, ?array $dynamicOutputs): ToolDefinition
    {
        try {
            $def = ToolDefinition::fromArray($raw);
        } catch (ToolDefinitionException $e) {
            throw new ToolException(\App\Extensions\Wording::of('工具定义不合法：').$e->errors[0], 'TOOL_DEFINITION_INVALID', 422, false, ['errors' => $e->errors]);
        }
        if ($dynamicOutputs !== null && $dynamicOutputs !== []) {
            $errors = [];
            $outputs = [];
            $seen = [];
            foreach (array_values($dynamicOutputs) as $i => $o) {
                if (! is_array($o)) {
                    continue;
                }
                $o['key'] = $o['key'] ?? ('f'.($i + 1));
                $spec = ParamSpec::fromArray($o, '目标字段 '.($i + 1), $errors, true);
                if ($spec !== null && ! isset($seen[$spec->key])) {
                    $seen[$spec->key] = true;
                    $outputs[] = $spec;
                }
            }
            if ($errors !== []) {
                throw new ToolException('目标字段不合法：'.$errors[0], 'TOOL_BAD_INPUT', 422, false, ['errors' => $errors]);
            }
            if ($outputs === []) {
                throw ToolException::needOutputs();
            }
            // 非动态工具只允许裁剪出参子集；动态工具整体替换
            if (! $def->dynamicOutputs) {
                $allowed = array_map(static fn (ParamSpec $p): string => $p->key, $def->outputs);
                $outputs = array_values(array_filter($def->outputs, static fn (ParamSpec $p): bool => isset($seen[$p->key])));
                if ($outputs === []) {
                    throw ToolException::badRequest(\App\Extensions\Wording::of('选择的目标字段与工具出参不匹配，可选：').implode(' / ', $allowed));
                }
            }
            $def = $def->withOutputs($outputs);
        }

        return $def;
    }

    private function doPublish(AiTool $tool, int $userId, ?string $note): void
    {
        Publisher::write($tool, $userId, $note);
    }

    /** @return list<string> */
    private function definitionErrors(array $raw): array
    {
        try {
            ToolDefinition::fromArray($raw);

            return [];
        } catch (ToolDefinitionException $e) {
            return $e->errors;
        }
    }

    private function uniqueKey(int $companyId, string $name, ?string $templateKey): string
    {
        $base = $templateKey ?? Str::slug($name, '_');
        if ($base === '' || preg_match('/^[a-z]/', $base) !== 1) {
            $base = 'tool_'.Str::lower(Str::random(6));
        }
        $base = substr($base, 0, 48);
        $key = $base;
        for ($i = 2; AiTool::query()->where('company_id', $companyId)->where('key', $key)->exists(); $i++) {
            $key = $base.'_'.$i;
        }

        return $key;
    }

    private function find(Request $request, int $tool, bool $builderOnly = true): AiTool
    {
        $model = AiTool::query()->where('company_id', $this->companyId($request))->whereKey($tool)->first();
        if ($model === null) {
            throw ToolException::notFound();
        }
        if ($builderOnly && ! $this->canBuild($request)) {
            throw ToolException::forbidden(ExtName::enabled() ? '没有权限，请联系企业管理员' : '当前账号不能修改 AI 小工具');
        }

        return $model;
    }

    private function findRun(Request $request, int $run): AiToolRun
    {
        $row = AiToolRun::query()->where('company_id', $this->companyId($request))->whereKey($run)->first();
        if ($row === null) {
            throw ToolException::notFound('运行记录不存在');
        }
        if (! $this->canBuild($request) && (int) $row->user_id !== $this->userId($request)) {
            throw ToolException::notFound('运行记录不存在');
        }

        return $row;
    }

    /** 搭建权限：AiAccessControl 算出的角色允许 write；ACL 关闭（测试）时一律允许 */
    private function canBuild(Request $request): bool
    {
        $role = $request->attributes->get('ai_role');
        if (! is_string($role)) {
            return ! (bool) config('atomic.acl_enabled', true);
        }

        return AclService::allows($role, 'write');
    }

    /** @return array<string, mixed> */
    private function present(AiTool $t, bool $withDraft, bool $withStats = true, ?array $trial = null): array
    {
        $published = $t->version > 0 ? AiToolVersion::definitionOf($t->id, (int) $t->version) : null;
        $out = [
            'id' => (int) $t->id,
            'key' => $t->key,
            'name' => $t->name,
            'description' => $t->description,
            'icon' => $t->icon,
            'category' => $t->category,
            'visibility' => $t->visibility,
            'status' => $t->status,
            'version' => (int) $t->version,
            'source' => $t->source,
            'source_key' => $t->source_key,
            'created_by' => $t->created_by,
            'updated_by' => $t->updated_by,
            'created_at' => $t->created_at?->toDateTimeString(),
            'updated_at' => $t->updated_at?->toDateTimeString(),
            'definition' => $published,
            'inputs' => $published['inputs'] ?? [],
            'outputs' => $published['outputs'] ?? [],
            'dynamic_outputs' => (bool) ($published['dynamic_outputs'] ?? false),
            'mode' => $published['logic']['mode'] ?? ($t->draft['logic']['mode'] ?? 'prompt'),
            // 含判断类出参：挂载时默认锁定版本（业务方案 §7.4）
            'has_judgement' => $this->hasJudgement($published),
            // 涉及个人信息：运行前要求企业已授权「个人信息处理」
            'personal_data' => (bool) ($published['personal_data'] ?? ($t->draft['personal_data'] ?? false)),
        ];
        if ($withDraft) {
            $out['draft'] = $t->draft;
            // MySQL 的 JSON 列会重排对象键序，比较前递归排一遍键
            $out['draft_dirty'] = $published !== null
                && json_encode(self::ksortDeep($published)) !== json_encode(self::ksortDeep($this->normalizeForCompare($t->draft)));
            if ($withStats) {
                $out['stats'] = $this->stats($t);
            }
        }
        if (ExtName::enabled() && ($withDraft || $trial !== null)) {
            $out['trial'] = $trial ?? $this->gate->state($t);
        }

        return $out;
    }

    private function hasJudgement(?array $published): bool
    {
        if ($published === null) {
            return false;
        }
        try {
            return ToolDefinition::fromArray($published)->hasJudgementOutput();
        } catch (ToolDefinitionException) {
            return false;
        }
    }

    private static function ksortDeep(mixed $v): mixed
    {
        // 工作流定义里空的配置 / 映射是对象（存成 {}）；库里读出来是数组，比较前统一成数组
        if ($v instanceof \stdClass) {
            $v = (array) $v;
        }
        if (! is_array($v)) {
            return $v;
        }
        $v = array_map(static fn ($x) => self::ksortDeep($x), $v);
        if (array_keys($v) !== range(0, count($v) - 1)) {
            ksort($v);
        }

        return $v;
    }

    private function normalizeForCompare(mixed $draft): mixed
    {
        try {
            return is_array($draft) ? ToolDefinition::fromArray($draft)->toArray() : $draft;
        } catch (ToolDefinitionException) {
            return $draft;
        }
    }

    /** @return array<string, mixed> */
    private function stats(AiTool $t): array
    {
        $base = AiToolRun::query()->where('tool_id', $t->id)->where('kind', AiToolRun::KIND_RUN);
        $total = (clone $base)->count();
        $succeeded = (clone $base)->where('status', AiToolRun::STATUS_SUCCEEDED)->count();
        $judged = (clone $base)->whereNotNull('accepted')->count();
        $accepted = (clone $base)->where('accepted', true)->count();

        return [
            'runs' => $total,
            'succeeded' => $succeeded,
            'success_rate' => $total > 0 ? round($succeeded / $total * 100) : null,
            'accept_rate' => $judged > 0 ? round($accepted / $judged * 100) : null,
            'points' => round((float) (clone $base)->sum('points'), 2),
            'avg_ms' => $succeeded > 0 ? (int) (clone $base)->where('status', AiToolRun::STATUS_SUCCEEDED)->avg('duration_ms') : null,
        ];
    }

    /** @return array<string, mixed> */
    private function presentRun(AiToolRun $r): array
    {
        return [
            'id' => (int) $r->id,
            'tool_id' => (int) $r->tool_id,
            'tool_version' => (int) $r->tool_version,
            'kind' => $r->kind,
            'status' => $r->status,
            'user_id' => $r->user_id,
            'context' => $r->context,
            'inputs_digest' => $r->inputs_digest,
            'outputs' => $r->outputs,
            'accepted' => $r->accepted,
            'model' => $r->model,
            'points' => (float) $r->points,
            'duration_ms' => $r->duration_ms,
            'error' => $r->error,
            'error_code' => $r->error_code,
            // 处理方式：prompt / ocr / workflow（这个字段是加工作流时才有的，更早的记录为空，按单步处理看）
            'mode' => $r->mode ?: 'prompt',
            'steps_total' => (int) $r->steps_total,
            'created_at' => $r->created_at?->toDateTimeString(),
        ];
    }
}
