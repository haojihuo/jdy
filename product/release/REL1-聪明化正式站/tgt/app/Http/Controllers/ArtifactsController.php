<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use App\Models\AiGenSession;
use App\Models\AiPattern;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;

/**
 * 阶段 6：审批流与打印模板。
 *
 * GET  /sessions/{id}/artifacts           已生成的产物概览
 * POST /sessions/{id}/artifacts           AI 选型 + 填参并展开
 * PUT  /sessions/{id}/artifacts           人工改选骨架/参数后重新展开
 * POST /sessions/{id}/artifacts/confirm   确认产物阶段
 */
class ArtifactsController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly ArtifactsService $artifacts,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
        private readonly PatternCatalog $patterns,
        private readonly DataFlowCatalog $dataFlows,
    ) {}

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'artifacts' => $this->presenter->artifacts($this->blueprints->latest($model)),
                'patterns' => $this->patternMenus($model),
            ],
        ]);
    }

    public function generate(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $record = $this->artifacts->generate($model);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'artifacts' => $this->presenter->artifacts($this->blueprints->latest($model)),
            ],
        ]);
    }

    public function update(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        // 收的是「选型 + 参数」，展开永远在服务端做，人工路径和 AI 路径产出同一种结构
        $data = $request->validate([
            'approval_flows' => ['present', 'array'],
            'approval_flows.*.columnKey' => ['required', 'string', 'max:64'],
            'approval_flows.*.patternCode' => ['required', 'string', 'max:64'],
            'approval_flows.*.params' => ['sometimes', 'array'],
            'print_templates' => ['present', 'array'],
            'print_templates.*.columnKey' => ['required', 'string', 'max:64'],
            'print_templates.*.patternCode' => ['required', 'string', 'max:64'],
            'print_templates.*.name' => ['sometimes', 'nullable', 'string', 'max:128'],
            'print_templates.*.params' => ['sometimes', 'array'],
            // 数据流可以整段不传：前端改审批和打印时不该顺手把报表清空
            'data_flows' => ['sometimes', 'array'],
            'data_flows.*.columnKey' => ['required', 'string', 'max:64'],
            'data_flows.*.flowCode' => ['required', 'string', 'max:64'],
            'data_flows.*.name' => ['sometimes', 'nullable', 'string', 'max:128'],
            'data_flows.*.params' => ['sometimes', 'array'],
            'confirm' => ['sometimes', 'boolean'],
        ]);

        $record = $this->artifacts->update(
            $model,
            $data['approval_flows'],
            $data['print_templates'],
            (bool) ($data['confirm'] ?? false),
            $this->userId($request),
            $data['data_flows'] ?? null,
        );

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'artifacts' => $this->presenter->artifacts($this->blueprints->latest($model)),
            ],
        ]);
    }

    public function confirm(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $updated = $this->artifacts->confirm($model, $this->userId($request));

        return response()->json(['data' => $this->presenter->session($updated)]);
    }

    public function printTemplate(Request $request, int $session, int $index): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $template = $this->presenter->printTemplate($this->blueprints->latest($model), $index);

        if ($template === null) {
            return ApiError::json('TEMPLATE_NOT_FOUND', 'ai.template_not_found', 404);
        }

        return response()->json(['data' => $template]);
    }

    public function dataFlow(Request $request, int $session, int $index): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $flow = $this->presenter->dataFlow($this->blueprints->latest($model), $index);

        if ($flow === null) {
            return ApiError::json('DATA_FLOW_NOT_FOUND', 'ai.data_flow_not_found', 404);
        }

        return response()->json(['data' => $flow]);
    }

    /** 前端下拉框用的骨架清单。有专家时把行业版式叠进去 */
    private function patternMenus(AiGenSession $session): array
    {
        $pack = $session->knowledgePack();
        $catalog = $this->patterns->withExpertTemplates($pack->printTemplates());

        $map = static fn (array $patterns): array => array_values(array_map(
            static fn (array $p): array => [
                'code' => $p['code'],
                'name' => $p['name'],
                'description' => $p['description'] ?? '',
            ],
            $patterns,
        ));

        return [
            AiPattern::KIND_APPROVAL_FLOW => $map($catalog->approvalPatterns()),
            AiPattern::KIND_PRINT_TEMPLATE => $map($catalog->printPatterns()),
            // 数据流版式只来自知识包，没有内置的那一份可叠
            'data_flow' => array_values(array_map(
                static fn (array $f): array => [
                    'code' => (string) ($f['code'] ?? ''),
                    'name' => (string) ($f['name'] ?? ''),
                    'description' => (string) ($f['description'] ?? ''),
                    'kind' => (string) ($f['kind'] ?? 'report'),
                    'source_form_key' => (string) ($f['source']['form_key'] ?? ''),
                ],
                $this->dataFlows->withExpertFlows($pack->dataFlows())->all(),
            )),
        ];
    }
}
