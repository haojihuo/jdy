<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\PagesController;
use App\Http\Controllers\RuntimeController;
use Illuminate\Support\Facades\Route;

/*
 * 全部接口都只从网关进来（/api/v1/pages/* 转发到这里），带内部口令和企业、用户信息。
 * 没有公开接口（分享链接以后做），没有给别的服务直接调的接口。
 */
Route::prefix('v1/pages')->middleware(['gateway.context', 'actor', 'throttle:page-api'])->group(function (): void {
    // ---- 看页面（能打开这个栏目的人）----
    Route::get('/by-column', [RuntimeController::class, 'byColumn']);
    Route::post('/{id}/query', [RuntimeController::class, 'query'])->whereNumber('id')
        ->withoutMiddleware('throttle:page-api')->middleware('throttle:page-query');

    // ---- 做页面（企业管理员 + 这个系统的设计权限）----
    Route::get('/', [PagesController::class, 'index']);
    // 写操作过套餐功能开关 f_custom_page（删除、撤下不拦：减东西不花钱）
    Route::post('/', [PagesController::class, 'store'])->middleware('billing.feature:f_custom_page');
    Route::get('/catalog', [PagesController::class, 'catalog']);
    Route::get('/{id}', [PagesController::class, 'show'])->whereNumber('id');
    Route::patch('/{id}', [PagesController::class, 'update'])->whereNumber('id')->middleware('billing.feature:f_custom_page');
    Route::delete('/{id}', [PagesController::class, 'destroy'])->whereNumber('id');
    Route::get('/{id}/versions', [PagesController::class, 'versions'])->whereNumber('id');
    Route::get('/{id}/versions/{vid}', [PagesController::class, 'version'])->whereNumber(['id', 'vid']);
    Route::post('/{id}/publish', [PagesController::class, 'publish'])->whereNumber('id')->middleware('billing.feature:f_custom_page');
    Route::post('/{id}/unpublish', [PagesController::class, 'unpublish'])->whereNumber('id');

    // ---- 页面助手（同样要设计权限，另外企业要在名单里；约定见 docs/assistant-api.md）----
    Route::prefix('/{id}/assistant')->whereNumber('id')->group(function (): void {
        // 界面每一两秒问一次进度：单独限流，不占别的接口的份
        Route::get('/state', [AssistantController::class, 'state'])->withoutMiddleware('throttle:page-api')->middleware('throttle:page-assist-poll');
        Route::get('/thread', [AssistantController::class, 'thread'])->withoutMiddleware('throttle:page-api')->middleware('throttle:page-assist-poll');
        // 让助手干活的三个入口过套餐功能开关 f_page_assist；停下、清空不拦
        Route::post('/messages', [AssistantController::class, 'send'])->middleware(['throttle:page-assist-send', 'billing.feature:f_page_assist']);
        Route::post('/answers', [AssistantController::class, 'answer'])->middleware('billing.feature:f_page_assist');
        Route::post('/plan', [AssistantController::class, 'plan'])->middleware('billing.feature:f_page_assist');
        Route::post('/stop', [AssistantController::class, 'stop']);
        Route::post('/reset', [AssistantController::class, 'reset']);
        Route::get('/shots/{sid}', [AssistantController::class, 'shot'])->whereNumber('sid');
    });

    // ---- 平台示例页（平台后台 X5）：企业管理员看发布中的模板，一键复制成自己页面的新一版 ----
    Route::get('/templates', [\App\Http\Controllers\PageTemplatesController::class, 'index']);
    Route::get('/templates/{tid}', [\App\Http\Controllers\PageTemplatesController::class, 'show'])->whereNumber('tid');

    // 要编译的：单独限流
    Route::middleware(['throttle:page-build', 'billing.feature:f_custom_page'])->group(function (): void {
        Route::post('/{id}/from-template', [\App\Http\Controllers\PageTemplatesController::class, 'apply'])->whereNumber('id');
        Route::post('/check', [PagesController::class, 'check']);
        Route::post('/{id}/versions', [PagesController::class, 'storeVersion'])->whereNumber('id');
        Route::post('/{id}/versions/{vid}/build', [PagesController::class, 'rebuild'])->whereNumber(['id', 'vid']);
    });
});

/*
 * 平台后台（契约 product/23 X5；方案 admin-plan/A4 C4、C10）：只给平台企业的超管 / 管理员。
 * 网关 /api/v1/pages/admin/* 照常经 PageBridge 转发（Jdy2PlatformRouteGuard 对 pages/admin* 要求 platform_admin），
 * 这里再由 platform.admin 核一遍（企业号在 page.platform_company_ids 里 + 等级 super_admin / admin）。说明见 PageAdminController。
 */
Route::prefix('v1/pages/admin')->middleware(['gateway.context', 'actor', 'platform.admin', 'throttle:page-api'])->group(function (): void {
    Route::get('/overview', [\App\Http\Controllers\PageAdminController::class, 'overview']);
    Route::get('/assist-access', [\App\Http\Controllers\PageAdminController::class, 'assistAccess']);
    Route::put('/assist-access', [\App\Http\Controllers\PageAdminController::class, 'updateAssistAccess']);
    Route::post('/assist-access/reset', [\App\Http\Controllers\PageAdminController::class, 'resetAssistAccess']);
    Route::get('/template-sources', [\App\Http\Controllers\PageAdminController::class, 'templateSources']);
    Route::get('/templates', [\App\Http\Controllers\PageAdminController::class, 'templates']);
    Route::post('/templates', [\App\Http\Controllers\PageAdminController::class, 'storeTemplate']);
    Route::get('/templates/{id}', [\App\Http\Controllers\PageAdminController::class, 'showTemplate'])->whereNumber('id');
    Route::patch('/templates/{id}', [\App\Http\Controllers\PageAdminController::class, 'updateTemplate'])->whereNumber('id');
    Route::post('/templates/{id}/publish', [\App\Http\Controllers\PageAdminController::class, 'publishTemplate'])->whereNumber('id');
    Route::post('/templates/{id}/unpublish', [\App\Http\Controllers\PageAdminController::class, 'unpublishTemplate'])->whereNumber('id');
    Route::delete('/templates/{id}', [\App\Http\Controllers\PageAdminController::class, 'destroyTemplate'])->whereNumber('id');
    Route::get('/sdk', [\App\Http\Controllers\PageAdminController::class, 'sdk']);
});

/*
 * 只给平台 ai-service 调的内部接口（契约 17 · A9：AI 生成系统时，按需求书给「自定义页面」栏目生成页面）。
 * 认 X-Ai-Internal-Token（AI_INTERNAL_TOKEN）；网关不转发 /api/v1/page-internal/*，浏览器够不着。
 * 生成走的还是页面助手（同一套沙箱编译、同一套数据清单校验和取数权限），只是不等人：问题自动按需求书回答、方案自动确认，
 * 编译通过的版本自动发布。权限照旧：交需求书的人要是企业管理员并且有这个系统的设计权限。
 */
Route::prefix('v1/page-internal')->middleware(['ai.internal', 'actor', 'throttle:page-api'])->group(function (): void {
    Route::get('/spec-capability', [\App\Http\Controllers\SpecPagesController::class, 'capability']);
    Route::post('/spec-runs', [\App\Http\Controllers\SpecPagesController::class, 'start'])
        ->middleware(['billing.feature:f_custom_page', 'billing.feature:f_page_assist']);
    Route::get('/spec-runs/{id}', [\App\Http\Controllers\SpecPagesController::class, 'status'])->whereNumber('id');
});

require __DIR__.'/customer_stats.php'; // W3（契约 22）：客户中心统计内部口（custops 调）
