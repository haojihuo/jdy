<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ModifyService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 工作台专属：用一句话 + 一组选中对象改系统。
 *
 * POST /sessions/{id}/modify
 *   { instruction, selection?: { kind, formKey?, flowCode?, ids[] } }
 *
 * 返回里的 resume_stage 告诉前端「还要不要继续推流水线」：非 null 就接着调
 * pipeline/advance，直到 done。
 */
class ModifyController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly ModifyService $modify,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function store(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'instruction' => ['required', 'string', 'min:2', 'max:2000'],
            'selection' => ['sometimes', 'array'],
            'selection.kind' => ['sometimes', 'string', 'in:field,flow_node,flow_branch,column,print,data_flow'],
            'selection.formKey' => ['sometimes', 'nullable', 'string', 'max:64'],
            // 数据流按版式 code 定位，它不挂在某一张表单上，所以不能复用 formKey
            'selection.flowCode' => ['sometimes', 'nullable', 'string', 'max:64'],
            'selection.ids' => ['sometimes', 'array'],
            'selection.ids.*' => ['string', 'max:128'],
        ]);

        $result = $this->modify->modify(
            $model,
            trim($data['instruction']),
            is_array($data['selection'] ?? null) ? $data['selection'] : [],
            $this->userId($request),
        );

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'reply' => $result['reply'],
                'ops' => $result['ops'],
                'notes' => $result['notes'],
                'needs_clarification' => $result['needs_clarification'],
                'resume_stage' => $result['resume_stage'],
                'blueprint_id' => $result['record']?->id,
                'version' => $result['record']?->version,
            ],
        ]);
    }
}
