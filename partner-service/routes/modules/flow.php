<?php

/*
 * B 包路由（契约 §3；P2 §7）。routes/api.php 已在 /api 前缀下，这里从 v1 写起。
 *   /api/v1/partner/flow/**            企业端（partner.web：网关令牌 + 伙伴上下文 + 限流）
 *   /api/v1/partner/admin/flow/**      平台端（partner.admin：再加平台管理员）
 *   /api/v1/internal/partner/flows/*   服务间（partner.internal：内部令牌）
 * 入驻 / 升级 / 退出 / 续费的发起在 A 的 /api/v1/partner/memberships/**，A 发事件后 B 自动建流程实例。
 */

use App\Modules\Flow\FlowServiceProvider;
use App\Modules\Flow\Http\AdminDefinitionController as D;
use App\Modules\Flow\Http\AdminResourceController as Res;
use App\Modules\Flow\Http\AdminRuntimeController as Rt;
use App\Modules\Flow\Http\EnterpriseController as E;
use App\Modules\Flow\Http\InternalController as In;
use Illuminate\Support\Facades\Route;

// 兜底：A 若没自动注册各模块的 ServiceProvider，这里补一次（幂等）
FlowServiceProvider::ensureRegistered();

$no = '[A-Z0-9]{8,32}';
$code = '[A-Z][A-Z0-9_]{1,47}';

Route::prefix('v1/partner/flow')->middleware('partner.web')->group(function () use ($no) {
    Route::get('eligibility', [E::class, 'eligibility']);
    Route::post('eligibility/refresh', [E::class, 'refresh']);
    Route::get('metrics', [E::class, 'metrics']);

    Route::get('applications', [E::class, 'index']);
    Route::post('applications', [E::class, 'store']);
    Route::get('by-membership/{id}', [E::class, 'byMembership'])->whereNumber('id');
    Route::prefix('applications/{no}')->where(['no' => $no])->group(function () {
        Route::get('/', [E::class, 'show']);
        Route::post('withdraw', [E::class, 'withdraw']);
        Route::prefix('nodes/{runId}')->whereNumber('runId')->group(function () {
            Route::get('/', [E::class, 'node']);
            Route::put('draft', [E::class, 'draft']);
            Route::post('submit', [E::class, 'submit']);
            Route::get('payment', [E::class, 'payment']);
            Route::post('exam/start', [E::class, 'examStart']);
            Route::post('training/progress', [E::class, 'trainingProgress']);
            Route::post('training/confirm', [E::class, 'trainingConfirm']);
        });
    });
    Route::get('exam-attempts/{id}', [E::class, 'examAttempt'])->whereNumber('id');
    Route::put('exam-attempts/{id}/answers', [E::class, 'examAnswer'])->whereNumber('id');
    Route::post('exam-attempts/{id}/submit', [E::class, 'examSubmit'])->whereNumber('id');
});

Route::prefix('v1/partner/admin/flow')->middleware('partner.admin')->group(function () use ($no, $code) {
    Route::get('node-types', [D::class, 'nodeTypes']);

    Route::get('flows', [D::class, 'flows']);
    Route::post('flows', [D::class, 'createFlow']);
    Route::prefix('flows/{code}')->where(['code' => $code])->group(function () {
        Route::get('draft', [D::class, 'draft']);
        Route::put('draft', [D::class, 'saveDraft']);
        Route::post('validate', [D::class, 'validateDraft']);
        Route::post('publish', [D::class, 'publish']);
        Route::post('dry-run', [D::class, 'dryRun']);
        Route::get('versions', [D::class, 'versions']);
        Route::get('versions/{version}', [D::class, 'version'])->whereNumber('version');
        Route::post('versions/{version}/copy', [D::class, 'copyVersion'])->whereNumber('version');
        Route::post('versions/{version}/archive', [D::class, 'archive'])->whereNumber('version');
    });
    Route::get('bindings', [D::class, 'bindings']);
    Route::put('bindings', [D::class, 'saveBindings']);

    Route::get('forms', [D::class, 'forms']);
    Route::post('forms', [D::class, 'createForm']);
    Route::get('forms/{code}/draft', [D::class, 'formDraft'])->where('code', $code);
    Route::put('forms/{code}/draft', [D::class, 'saveFormDraft'])->where('code', $code);
    Route::post('forms/{code}/publish', [D::class, 'publishForm'])->where('code', $code);

    Route::get('metrics', [D::class, 'metrics']);
    Route::get('thresholds', [D::class, 'thresholds']);
    Route::get('condition-sets', [D::class, 'conditionSets']); // J 包套餐配置页下拉
    Route::post('thresholds', [D::class, 'saveThreshold']);
    Route::put('threshold-bindings', [D::class, 'bindThreshold']);
    Route::post('thresholds/preview', [D::class, 'previewThreshold']);

    Route::get('tasks', [Rt::class, 'tasks']);
    Route::post('tasks/{id}/claim', [Rt::class, 'claim'])->whereNumber('id');
    Route::post('tasks/{id}/release', [Rt::class, 'release'])->whereNumber('id');
    Route::post('tasks/{id}/actions', [Rt::class, 'act'])->whereNumber('id');
    Route::post('tasks/batch-actions', [Rt::class, 'batch']);

    Route::get('instances', [Rt::class, 'instances']);
    Route::get('instances/{no}', [Rt::class, 'instance'])->where('no', $no);
    Route::post('instances/{no}/intervene', [Rt::class, 'intervene'])->where('no', $no);
    Route::get('interventions', [Rt::class, 'interventions']);
    Route::post('interventions/{id}/approve', [Rt::class, 'approveIntervention'])->whereNumber('id');
    Route::post('interventions/{id}/reject', [Rt::class, 'rejectIntervention'])->whereNumber('id');

    Route::get('{res}', [Res::class, 'index'])->where('res', 'review-posts|exam-banks|exam-papers|trainings|contract-templates');
    Route::get('{res}/{code}', [Res::class, 'show'])->where(['res' => 'review-posts|exam-banks|exam-papers|trainings|contract-templates', 'code' => $code]);
    Route::put('{res}/{code}', [Res::class, 'save'])->where(['res' => 'review-posts|exam-banks|exam-papers|trainings|contract-templates', 'code' => $code]);
});

Route::prefix('v1/internal/partner/flows')->middleware('partner.internal')->group(function () use ($no) {
    Route::post('start', [In::class, 'start']);
    Route::get('eligibility', [In::class, 'eligibility']);
    Route::get('instances/{no}', [In::class, 'instance'])->where('no', $no);
});
