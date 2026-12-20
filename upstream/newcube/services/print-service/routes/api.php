<?php

use App\Http\Controllers\PrintTemplateController;
use App\Http\Controllers\PrintTemplatePresetController;
use Illuminate\Support\Facades\Route;

/*
| 打印原子服务路由。
| 网关保持资源路径转发：backend /api/v1/print-templates/* →
| 本服务 /api/v1/print-templates/*；预置模板同理，
| 透传 Authorization、X-Company-Id、X-User-Id、X-System-Id。
*/
Route::prefix('v1')->group(function () {
    Route::get('/ping', function () {
        return response()->json([
            'service' => config('app.name'),
            'capability' => config('service.capability'),
            'message' => 'pong',
        ]);
    });

    Route::get('/print-templates', [PrintTemplateController::class, 'index']);
    Route::get('/print-templates/{id}', [PrintTemplateController::class, 'show'])->whereNumber('id');
    Route::post('/print-templates', [PrintTemplateController::class, 'store']);
    Route::put('/print-templates/{id}', [PrintTemplateController::class, 'update'])->whereNumber('id');
    Route::delete('/print-templates/{id}', [PrintTemplateController::class, 'destroy'])->whereNumber('id');
    Route::patch('/print-templates/{id}/default', [PrintTemplateController::class, 'setDefault'])->whereNumber('id');
    Route::post('/print-templates/{id}/export', [PrintTemplateController::class, 'export'])->whereNumber('id');
    Route::post('/print-templates/{id}/export-batch', [PrintTemplateController::class, 'exportBatch'])->whereNumber('id');

    Route::get('/print-template-presets', [PrintTemplatePresetController::class, 'index']);
    Route::get('/print-template-presets/{id}', [PrintTemplatePresetController::class, 'show'])->whereNumber('id');
});
