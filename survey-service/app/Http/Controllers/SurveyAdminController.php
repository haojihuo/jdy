<?php

namespace App\Http\Controllers;

use App\Models\SurveyTemplate;
use App\Support\Audit\PlatformAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 平台后台「消息与内容 → 平台模板 → 问卷」（平台后台 X5；契约 product/23 X5；方案 admin-plan/A4 C10、§2.5）。
 * 路由 /api/v1/survey/admin/*，中间件 gateway.context → actor → platform.admin（平台企业超管 / 管理员 + 网关口令强制）。
 *
 * 流程：平台企业的人在问卷里照常「另存为模板」（企业模板，company_id = 平台企业）→ 这里「发布为平台模板」（is_platform = true）
 * → 所有企业的「从模板创建」里都能看到、能用（只读，和内置模板一样）。下架 = is_platform 改回 false，已经用它建好的问卷不受影响。
 *
 *   GET   /admin/templates                    平台企业自己的模板（可发布 / 已发布）+ 内置模板（只读，标 builtin）
 *   GET   /admin/templates/{id}               带题目（预览）
 *   PATCH /admin/templates/{id}               改名称、分类、说明（只限平台企业的模板）                审计
 *   POST  /admin/templates/{id}/publish       发布为平台模板 {reason, confirm:true}                     L2 + 审计
 *   POST  /admin/templates/{id}/unpublish     下架 {reason, confirm:true}                                L2 + 审计
 */
class SurveyAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cid = $this->companyId($request);
        $items = SurveyTemplate::query()
            ->where(fn ($q) => $q->where('company_id', $cid)->orWhere('company_id', 0))
            ->orderByDesc('is_platform')->orderBy('company_id')->orderByDesc('use_count')->orderBy('id')
            ->get()
            ->map(fn (SurveyTemplate $t): array => $this->brief($t));

        return response()->json(['data' => $items->values()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $t = $this->find($request, $id, true);

        return response()->json(['data' => $this->brief($t) + ['schema' => $t->schema, 'settings' => $t->settings]]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $t = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $before = ['name' => $t->name, 'category' => $t->category, 'description' => $t->description];
        if (isset($data['name'])) {
            $t->name = trim((string) $data['name']);
        }
        if (array_key_exists('description', $data)) {
            $t->description = $data['description'] === null ? null : trim((string) $data['description']);
        }
        if (array_key_exists('category', $data)) {
            $t->category = trim((string) ($data['category'] ?? '')) ?: 'custom';
        }
        $t->save();
        PlatformAudit::record($request, 'survey.template.update', 'survey_template', (string) $t->id,
            ['before' => $before, 'after' => ['name' => $t->name, 'category' => $t->category, 'description' => $t->description]]);

        return response()->json(['data' => $this->brief($t)]);
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        return $this->setPlatform($request, $id, true);
    }

    public function unpublish(Request $request, int $id): JsonResponse
    {
        return $this->setPlatform($request, $id, false);
    }

    // ------------------------------------------------------------------

    private function setPlatform(Request $request, int $id, bool $on): JsonResponse
    {
        $t = $this->find($request, $id);
        $reason = trim((string) $request->input('reason', ''));
        if ($request->input('confirm') !== true || mb_strlen($reason) < 2 || mb_strlen($reason) > 200) {
            return response()->json(['code' => 'CONFIRM_REQUIRED', 'message' => '这项改动影响所有企业：请二次确认并写明原因（2–200 字）'], 422);
        }
        if ($t->is_platform === $on) {
            return response()->json(['code' => 'SURVEY_TEMPLATE_STATE', 'message' => $on ? '已经是平台模板了' : '这个模板没有发布为平台模板'], 409);
        }
        $t->is_platform = $on;
        if ($on) {
            $t->published_by = $this->userId($request);
            $t->published_at = now();
        }
        $t->save();
        PlatformAudit::record($request, $on ? 'survey.template.publish' : 'survey.template.unpublish', 'survey_template', (string) $t->id,
            ['before' => ['is_platform' => ! $on], 'after' => ['is_platform' => $on, 'name' => $t->name]], $reason);

        return response()->json(['data' => $this->brief($t)]);
    }

    /** 平台企业自己的模板；$allowBuiltin 时内置模板也能看（只读） */
    private function find(Request $request, int $id, bool $allowBuiltin = false): SurveyTemplate
    {
        $t = SurveyTemplate::query()->where('company_id', $this->companyId($request))->find($id);
        if ($t === null && $allowBuiltin) {
            $t = SurveyTemplate::query()->where('company_id', 0)->find($id);
        }
        if ($t === null) {
            abort(404, $allowBuiltin ? '模板不存在' : '模板不存在（内置模板不能在这里改；要发布的模板先在平台企业的问卷里「另存为模板」）');
        }

        return $t;
    }

    /** @return array<string, mixed> */
    private function brief(SurveyTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'category' => $t->category,
            'description' => $t->description,
            'color' => $t->color,
            'builtin' => $t->isBuiltin(),
            'is_platform' => (bool) $t->is_platform,
            'question_count' => $t->question_count,
            'use_count' => $t->use_count,
            'creator_id' => $t->creator_id,
            'published_by' => $t->published_by,
            'published_at' => $t->published_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
        ];
    }

    private function companyId(Request $request): int
    {
        return (int) $request->attributes->get('company_id', 0);
    }

    private function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }
}
