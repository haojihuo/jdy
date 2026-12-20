<?php

namespace App\Http\Controllers;

use App\Domain\Expert\ExpertRouter;
use App\Domain\Expert\ExpertService;
use App\Domain\Expert\KnowledgePack;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\ExpertPresenter;
use App\Models\AiExpert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 专家的管理接口，供「基础设置 → AI 工作流管理」页面使用。
 *
 * 写操作一律先过 assertWritable：平台内置专家全租户共享，租户改不得。
 */
class ExpertController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly ExpertService $experts,
        private readonly ExpertPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'active_only' => ['sometimes', 'boolean'],
        ]);

        $platform = $this->isPlatformCompany($request);

        $experts = $this->experts->visible(
            $this->companyId($request),
            (bool) ($data['active_only'] ?? false),
        );

        return response()->json([
            'data' => $experts->map(fn (AiExpert $e): array => $this->presenter->expert($e, $platform))->all(),
        ]);
    }

    public function show(Request $request, int $expert): JsonResponse
    {
        $model = $this->experts->find($this->companyId($request), $expert);

        return response()->json([
            'data' => $this->presenter->expert($model, $this->isPlatformCompany($request)) + [
                'pack' => $model->currentPack()?->pack_json,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            'name' => ['required', 'string', 'max:128'],
            'description' => ['sometimes', 'nullable', 'string', 'max:512'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:64'],
            'domain' => ['sometimes', 'nullable', 'string', 'max:64'],
            'routing_hints' => ['sometimes', 'nullable', 'array'],
            'persona' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'status' => ['sometimes', 'string', 'in:active,disabled'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            // 只有平台公司传这个才有效，服务层会再挡一次
            'is_builtin' => ['sometimes', 'boolean'],
        ]);

        $platform = $this->isPlatformCompany($request);

        $model = $this->experts->create(
            $this->companyId($request),
            $this->userId($request),
            $data,
            $platform,
        );

        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.create', ['after' => ['code' => $model->code, 'status' => $model->status]]); // X4 审计

        return response()->json(['data' => $this->presenter->expert($model, $platform)], 201);
    }

    public function update(Request $request, int $expert): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $platform = $this->isPlatformCompany($request);
        $model = $this->experts->find($this->companyId($request), $expert);
        $this->experts->assertWritable($model, $platform);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:128'],
            'description' => ['sometimes', 'nullable', 'string', 'max:512'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:64'],
            'domain' => ['sometimes', 'nullable', 'string', 'max:64'],
            'routing_hints' => ['sometimes', 'nullable', 'array'],
            'persona' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'status' => ['sometimes', 'string', 'in:active,disabled'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ]);

        $updated = $this->experts->update($model, $data);
        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $updated, 'ai.expert.update', ['after' => array_intersect_key($data, array_flip(['name', 'status', 'domain', 'sort_order']))]); // X4 审计

        return response()->json([
            'data' => $this->presenter->expert($updated, $platform),
        ]);
    }

    public function destroy(Request $request, int $expert): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $model = $this->experts->find($this->companyId($request), $expert);
        $this->experts->assertWritable($model, $this->isPlatformCompany($request));
        $this->experts->delete($model);
        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.delete'); // X4 审计

        return response()->json(['data' => ['id' => $model->id, 'deleted' => true]]);
    }

    // ---------- 知识包版本 ----------

    public function packs(Request $request, int $expert): JsonResponse
    {
        $model = $this->experts->find($this->companyId($request), $expert);

        $packs = $model->packs()->orderByDesc('version')->get();

        return response()->json([
            'data' => $packs->map(fn ($p): array => $this->presenter->pack($p))->all(),
        ]);
    }

    public function pack(Request $request, int $expert, int $version): JsonResponse
    {
        $model = $this->experts->find($this->companyId($request), $expert);
        $pack = $model->packs()->where('version', $version)->firstOrFail();

        return response()->json(['data' => $this->presenter->pack($pack, true)]);
    }

    /**
     * 手改知识包。
     *
     * 编译出来的东西总有要人来兜的地方（漏了一个模块、字段写错了），所以直接
     * 开放整包编辑。改动落成新版本，不覆盖旧的。
     */
    public function savePack(Request $request, int $expert): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $platform = $this->isPlatformCompany($request);
        $model = $this->experts->find($this->companyId($request), $expert);
        $this->experts->assertWritable($model, $platform);

        $data = $request->validate([
            'pack' => ['required', 'array'],
            'pack.modules' => ['sometimes', 'array'],
            'pack.questions' => ['sometimes', 'array'],
            'pack.completeness_rules' => ['sometimes', 'array'],
            'pack.glossary' => ['sometimes', 'array'],
        ]);

        // 过一遍值对象再存：把不该在的键剔掉，也顺手把统计算准
        $pack = KnowledgePack::fromArray($data['pack']);

        $record = $this->experts->publishPack($model, [
            'modules' => $pack->modules(),
            'questions' => $pack->questions(),
            'completeness_rules' => $pack->completenessRules(),
            'glossary' => $pack->glossary(),
        ], $this->userId($request));

        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.pack_save', ['after' => ['version' => $record->version]]); // X4 审计

        return response()->json(['data' => $this->presenter->pack($record, true)], 201);
    }

    public function activatePack(Request $request, int $expert, int $version): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $model = $this->experts->find($this->companyId($request), $expert);
        $this->experts->assertWritable($model, $this->isPlatformCompany($request));

        $activated = $this->experts->activatePack($model, $version);
        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.pack_activate', ['after' => ['version' => $version]]); // X4 审计

        return response()->json([
            'data' => $this->presenter->pack($activated),
        ]);
    }

    /**
     * 拿一句需求空跑一次意图路由。
     *
     * 不建会话、不记消息、不动预算 —— 配完路由线索若没法验证，就只能等真用户
     * 撞上来才知道配错了。
     */
    public function routeTest(Request $request, ExpertRouter $router): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $data = $request->validate([
            'requirement' => ['required', 'string', 'min:2', 'max:2000'],
        ]);

        return response()->json([
            'data' => $router->route($this->companyId($request), $data['requirement']),
        ]);
    }
}
