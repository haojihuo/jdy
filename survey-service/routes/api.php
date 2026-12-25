<?php

use App\Http\Controllers\FileController;
use App\Http\Controllers\FillController;
use App\Http\Controllers\ResponseController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\SurveyController;
use App\Http\Controllers\SurveyIoController;
use App\Http\Controllers\TemplateController;
use Illuminate\Support\Facades\Route;

/*
 * 管理接口：经网关 /api/v1/survey/** 透传到这里（自动带 /api 前缀），带租户上下文（X-Company-Id / X-User-Id / X-User-Name）。
 * 需登录填写：同样经网关鉴权后透传，路径 /api/v1/survey/fill/**。
 * 公开填写：网关 /api/v1/survey-public/** 不鉴权透传（只带 X-Forwarded-For / User-Agent）。
 */
Route::middleware(['gateway.context', 'actor'])->prefix('v1/survey')->group(function (): void {
    Route::get('/me', [SurveyController::class, 'me']);

    // R1：管理端（建、改、发布、统计、答卷、模板）要「AI 应用权限 → 问卷管理」；下面的「需登录填写」不受影响
    Route::middleware(\App\Http\Middleware\RequireSurveyManage::class)->group(function (): void {
    // 问卷
    Route::get('/surveys', [SurveyController::class, 'index']);
    // 管理端写操作过套餐功能开关 f_survey（删除、暂停、结束不拦：减东西不花钱）；填写端不拦
    Route::post('/surveys', [SurveyController::class, 'store'])->middleware('billing.feature:f_survey');
    Route::get('/surveys/{id}', [SurveyController::class, 'show'])->whereNumber('id');
    Route::put('/surveys/{id}', [SurveyController::class, 'update'])->whereNumber('id')->middleware('billing.feature:f_survey');
    Route::delete('/surveys/{id}', [SurveyController::class, 'destroy'])->whereNumber('id');
    Route::post('/surveys/{id}/copy', [SurveyController::class, 'copy'])->whereNumber('id')->middleware('billing.feature:f_survey');
    Route::post('/surveys/{id}/publish', [SurveyController::class, 'publish'])->whereNumber('id')->middleware('billing.feature:f_survey');
    Route::post('/surveys/{id}/pause', [SurveyController::class, 'pause'])->whereNumber('id');
    Route::post('/surveys/{id}/resume', [SurveyController::class, 'resume'])->whereNumber('id')->middleware('billing.feature:f_survey');
    Route::post('/surveys/{id}/end', [SurveyController::class, 'end'])->whereNumber('id');
    Route::post('/surveys/{id}/save-as-template', [TemplateController::class, 'saveFromSurvey'])->whereNumber('id')->middleware('billing.feature:f_survey');
    Route::get('/surveys/{id}/qrcode', [SurveyController::class, 'qrcode'])->whereNumber('id');

    // 题目导入导出（契约 product/68）。答卷导出保持 GET：网关会拦没有问卷功能的企业的写请求，已有数据要一直能导
    Route::get('/import/template', [SurveyIoController::class, 'template']);
    Route::post('/import/preview', [SurveyIoController::class, 'preview'])->middleware('billing.feature:f_survey');
    Route::post('/import/commit', [SurveyIoController::class, 'commit'])->middleware('billing.feature:f_survey');
    Route::post('/surveys/{id}/import/undo', [SurveyIoController::class, 'undo'])->whereNumber('id');
    Route::get('/surveys/{id}/questions/export', [SurveyIoController::class, 'exportQuestions'])->whereNumber('id');

    // 统计 / 答卷
    Route::get('/surveys/{id}/stats', [StatsController::class, 'show'])->whereNumber('id');
    Route::get('/surveys/{id}/responses', [ResponseController::class, 'index'])->whereNumber('id');
    Route::get('/surveys/{id}/responses/export', [ResponseController::class, 'export'])->whereNumber('id');
    Route::get('/surveys/{id}/responses/{rid}', [ResponseController::class, 'show'])->whereNumber('id')->whereNumber('rid');
    Route::delete('/surveys/{id}/responses/{rid}', [ResponseController::class, 'destroy'])->whereNumber('id')->whereNumber('rid');
    Route::get('/files/{file_id}', [FileController::class, 'download']);

    // 模板
    Route::get('/templates', [TemplateController::class, 'index']);
    Route::get('/templates/{id}', [TemplateController::class, 'show'])->whereNumber('id');
    Route::post('/templates/{id}/use', [TemplateController::class, 'use'])->whereNumber('id')->middleware('billing.feature:f_survey');
    Route::delete('/templates/{id}', [TemplateController::class, 'destroy'])->whereNumber('id');
    });

    // 需登录填写（企业成员）
    Route::get('/fill/{code}', [FillController::class, 'showAuthed']);
    Route::post('/fill/{code}/responses', [FillController::class, 'submitAuthed'])->middleware('throttle:survey-submit');
    Route::post('/fill/{code}/attempt', [FillController::class, 'attemptAuthed']);
    Route::post('/fill/{code}/files', [FillController::class, 'uploadAuthed'])->middleware('throttle:survey-upload');
});

/*
 * 平台后台 X5（契约 product/23 X5）：问卷平台模板。只给平台企业的超管 / 管理员；网关口令强制（说明见 SurveyAdminController、RequirePlatformAdmin）。
 */
Route::middleware(['gateway.context', 'actor', 'platform.admin'])->prefix('v1/survey/admin')->group(function (): void {
    Route::get('/templates', [\App\Http\Controllers\SurveyAdminController::class, 'index']);
    Route::get('/templates/{id}', [\App\Http\Controllers\SurveyAdminController::class, 'show'])->whereNumber('id');
    Route::patch('/templates/{id}', [\App\Http\Controllers\SurveyAdminController::class, 'update'])->whereNumber('id');
    Route::post('/templates/{id}/publish', [\App\Http\Controllers\SurveyAdminController::class, 'publish'])->whereNumber('id');
    Route::post('/templates/{id}/unpublish', [\App\Http\Controllers\SurveyAdminController::class, 'unpublish'])->whereNumber('id');
});

Route::middleware(['throttle:survey-public'])->prefix('v1/survey-public')->group(function (): void {
    Route::get('/{code}', [FillController::class, 'showPublic']);
    Route::post('/{code}/responses', [FillController::class, 'submitPublic'])->middleware('throttle:survey-submit');
    Route::post('/{code}/attempt', [FillController::class, 'attemptPublic']);
    Route::post('/{code}/files', [FillController::class, 'uploadPublic'])->middleware('throttle:survey-upload');
});

require __DIR__.'/customer_stats.php'; // W3（契约 22）：客户中心统计内部口（custops 调）
