<?php

use App\Http\Controllers\OssFilesController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 联调/验收：租户库 MySQL + Mongo 最小 CRUD 探针；请求头 X-Company-Id
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);

    Route::post('/oss/files', [OssFilesController::class, 'store']);
    Route::get('/oss/files/{id}', [OssFilesController::class, 'show']);
    Route::get('/oss/files/{id}/raw', [OssFilesController::class, 'raw'])->whereNumber('id');
    Route::get('/oss/files/{id}/content', [OssFilesController::class, 'content']);
    Route::post('/oss/files/{id}/temporary-url', [OssFilesController::class, 'temporaryUrl']);
    Route::delete('/oss/files/{id}', [OssFilesController::class, 'destroy']);
    Route::post('/oss/files/{id}/restore', [OssFilesController::class, 'restore']);
    Route::post('/oss/files/{id}/purge', [OssFilesController::class, 'purge']);
    Route::get('/oss/recycle-bin', [OssFilesController::class, 'recycleBin']);
    Route::post('/oss/files/{id}/thumbnails', [OssFilesController::class, 'thumbnails']);
});
