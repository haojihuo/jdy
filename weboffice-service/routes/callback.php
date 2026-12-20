<?php

use App\Http\Controllers\ContentController;
use App\Http\Controllers\WpsCallbackController;
use Illuminate\Support\Facades\Route;

/*
 * 两组无状态路由（无 /api 前缀、不走 web/api 中间件组）：
 *  1. /v3/3rd/**   WPS 集群 → 本服务的回调（WPS-2 签名 + X-WebOffice-Token）。
 *                  控制台里回调地址填 WEBOFFICE_PUBLIC_BASE，WPS 直接在后面拼 /v3/3rd/...
 *  2. /files/**    签名直链：WPS 集群拉文件 / 推保存
 */

$fileIdPattern = '[A-Za-z0-9][A-Za-z0-9_]{0,46}';

Route::middleware(['wps.signature', 'wps.token'])->prefix('v3/3rd')->group(function () use ($fileIdPattern): void {
    Route::get('/users', [WpsCallbackController::class, 'users']);
    Route::post('/onnotify', [WpsCallbackController::class, 'notify']);

    Route::prefix('files/{file_id}')->where(['file_id' => $fileIdPattern])->group(function (): void {
        Route::get('/', [WpsCallbackController::class, 'info']);
        Route::get('/download', [WpsCallbackController::class, 'download']);
        Route::get('/permission', [WpsCallbackController::class, 'permission']);
        Route::get('/watermark', [WpsCallbackController::class, 'watermark']);
        Route::put('/name', [WpsCallbackController::class, 'rename']);

        Route::get('/upload/prepare', [WpsCallbackController::class, 'uploadPrepare']);
        Route::post('/upload/address', [WpsCallbackController::class, 'uploadAddress']);
        Route::post('/upload/complete', [WpsCallbackController::class, 'uploadComplete']);
        Route::post('/upload', [WpsCallbackController::class, 'uploadSingle']);

        Route::get('/versions', [WpsCallbackController::class, 'versions']);
        Route::get('/versions/{version}', [WpsCallbackController::class, 'version'])->whereNumber('version');
        Route::get('/versions/{version}/download', [WpsCallbackController::class, 'versionDownload'])->whereNumber('version');
    });
});

Route::prefix('files/{file_id}')->where(['file_id' => $fileIdPattern])->group(function (): void {
    Route::get('/content', [ContentController::class, 'download']);
    Route::put('/content', [ContentController::class, 'upload']);
    Route::post('/content', [ContentController::class, 'upload']);
});
