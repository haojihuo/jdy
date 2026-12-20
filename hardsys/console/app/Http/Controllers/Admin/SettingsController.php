<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Llm\ModelOverrides;
use App\Llm\ModelRegistry;
use App\Models\HsAudit;
use App\Models\HsModelEval;
use App\Models\HsSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 工作台「设置 → 模型」：看阶段路由 + 评测分数，改路由不发版。
 */
class SettingsController extends Controller
{
    public function models(Request $request, ModelRegistry $registry): JsonResponse
    {
        $cfg = (array) config('models');
        $effective = ModelOverrides::apply($cfg);
        $models = [];
        foreach ($effective['models'] as $id => $m) {
            $spec = $registry->hasModel((string) $id) ? $registry->spec((string) $id) : null;
            $models[] = ['id' => $id, 'provider' => $m['provider'] ?? null, 'label' => $m['label'] ?? $id, 'enabled' => (bool) ($m['enabled'] ?? true), 'vision' => (bool) ($m['vision'] ?? false), 'configured' => $spec ? $registry->providerConfigured($spec->provider) : false, 'notes' => $m['notes'] ?? null];
        }
        $stages = [];
        foreach ($effective['stages'] as $stage => $s) {
            $stages[] = ['stage' => $stage, 'label' => $s['label'] ?? $stage, 'primary' => $s['primary'] ?? null, 'reviewer' => $s['reviewer'] ?? null, 'arbiter' => $s['arbiter'] ?? null, 'fallback' => array_values((array) ($s['fallback'] ?? [])), 'escalate' => array_values((array) ($s['escalate'] ?? [])), 'effort' => $s['effort'] ?? null, 'max_tokens' => $s['max_tokens'] ?? null, 'default' => $cfg['stages'][$stage] ?? null];
        }
        // 评测分数：每个 suite × model 的最近一批平均分
        $scores = HsModelEval::query()
            ->select('suite', 'model', DB::raw('AVG(score) as avg_score'), DB::raw('COUNT(*) as n'), DB::raw('MAX(created_at) as last_at'), DB::raw('SUM(CASE WHEN passed THEN 1 ELSE 0 END) as passed'))
            ->groupBy('suite', 'model')->get()
            ->map(fn ($r): array => ['suite' => $r->suite, 'model' => $r->model, 'avg_score' => round((float) $r->avg_score, 3), 'n' => (int) $r->n, 'passed' => (int) $r->passed, 'last_at' => $r->last_at])->all();

        return response()->json(['models' => $models, 'stages' => $stages, 'overrides' => HsSetting::get(ModelOverrides::KEY, []), 'scores' => $scores, 'can_edit' => $this->isPlatformSuperAdmin($request)]);
    }

    public function putModels(Request $request, ModelRegistry $registry): JsonResponse
    {
        // 模型路由覆盖存在 hs_settings 里，是全平台一份、没有企业维度：只有平台企业的超管能改（审计 Z-051）
        if (! $this->isPlatformSuperAdmin($request)) {
            return response()->json(['code' => 'HS_PLATFORM_ONLY', 'message' => '模型路由是全平台设置，只有平台企业的超级管理员可以修改'], 403);
        }
        $data = $request->validate(['stages' => ['required', 'array']]);
        $clean = ModelOverrides::save($data['stages'], (int) $request->attributes->get('user_id'), $registry);
        HsAudit::record('admin', 'admin.settings.models', ['company_id' => (int) $request->attributes->get('company_id'), 'user_id' => (int) $request->attributes->get('user_id'), 'ip' => $request->ip()], 'ok', 'models.stages', ['stages' => array_keys($clean)]);

        return response()->json(['ok' => true, 'overrides' => $clean]);
    }

    /** 平台企业（HS_PLATFORM_COMPANY_IDS）的超管；等级取 hs.admin 中间件查好的成员画像 */
    private function isPlatformSuperAdmin(Request $request): bool
    {
        $companyId = (int) $request->attributes->get('company_id');
        $member = (array) $request->attributes->get('member', []);

        return in_array($companyId, (array) config('hardsys.platform_company_ids', []), true) && ($member['level'] ?? '') === 'super_admin';
    }
}
