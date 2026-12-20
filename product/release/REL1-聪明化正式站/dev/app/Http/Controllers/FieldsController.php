<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Stages\FieldsService;
use App\Domain\Generation\Stages\RelationsService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 阶段 4-5：表单字段与跨表单关联。
 *
 * GET  /sessions/{id}/fields                触发表单字段概览
 * POST /sessions/{id}/fields                并发生成字段（可只重跑指定表单）
 * PUT  /sessions/{id}/fields/{columnKey}    提交人工编辑后的某张表单
 * POST /sessions/{id}/fields/confirm        确认字段阶段
 * POST /sessions/{id}/relations             解析跨表单关联
 */
class FieldsController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly FieldsService $fields,
        private readonly RelationsService $relations,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'fields' => $this->presenter->fields($this->blueprints->latest($model)),
            ],
        ]);
    }

    public function form(Request $request, int $session, string $columnKey): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json([
            'data' => $this->presenter->form($this->blueprints->latest($model), $columnKey),
        ]);
    }

    public function generate(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            // 只重跑失败或用户不满意的表单，别把整批 token 再烧一遍
            'column_keys' => ['sometimes', 'array'],
            'column_keys.*' => ['string', 'max:64'],
        ]);

        $record = $this->fields->generate($model, $data['column_keys'] ?? []);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'fields' => $this->presenter->fields($this->blueprints->latest($model)),
            ],
        ]);
    }

    public function update(Request $request, int $session, string $columnKey): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:50'],
            'fields' => ['required', 'array'],
            'confirm' => ['sometimes', 'boolean'],
        ]);

        $record = $this->fields->updateForm(
            $model,
            $columnKey,
            $data['fields'],
            $data['title'] ?? null,
            (bool) ($data['confirm'] ?? false),
            $this->userId($request),
        );

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'form' => $this->presenter->form($this->blueprints->latest($model), $columnKey),
            ],
        ]);
    }

    public function confirm(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $updated = $this->fields->confirm($model, $this->userId($request));

        return response()->json(['data' => $this->presenter->session($updated)]);
    }

    public function relations(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $record = $this->relations->resolve($model, $this->userId($request));

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'relations' => $this->presenter->relations($this->blueprints->latest($model)),
            ],
        ]);
    }
}
