<?php

/*
 * Q3 代建站与授权（契约 product/29 J5；交接单 product/site-handoff/Q3.md）。由 S1 routes/api.php 末尾按文件名自动 require（S1-接口 §7），已在 /api 之下。
 *
 *   企业端（S1 site.tenant：网关口令 + 企业管理员）  /api/v1/website/delegate/*   授权管理、访问记录、确认发布、待办
 *   服务商端（PartnerGateway：网关口令 + 服务商自己的企业身份） /api/v1/site-delegate/*   代建项目、指派员工、结束授权、撤回发布申请、网关解析口
 *   代建编辑本身不在这里：网关 /api/v1/website-delegate/{grant}/* → 本服务 /api/v1/website/*（DelegateIdentity 识别与收窄）。
 */

use App\SiteDelegate\Http\Controllers\PartnerDelegateController as P;
use App\SiteDelegate\Http\Controllers\TenantDelegateController as T;
use App\SiteDelegate\Http\Middleware\PartnerGateway;
use Illuminate\Support\Facades\Route;

$no = '[A-Z0-9]{10,32}';

Route::prefix('v1/website/delegate')->middleware(['site.tenant'])->group(function () use ($no): void {
    Route::get('grants', [T::class, 'grants']);
    Route::get('candidates', [T::class, 'candidates']);
    Route::post('grants', [T::class, 'create']);
    Route::post('grants/{grantNo}/renew', [T::class, 'renew'])->where('grantNo', $no);
    Route::patch('grants/{grantNo}', [T::class, 'update'])->where('grantNo', $no);
    Route::post('grants/{grantNo}/revoke', [T::class, 'revoke'])->where('grantNo', $no);
    Route::get('grants/{grantNo}/logs', [T::class, 'logs'])->where('grantNo', $no);
    Route::get('publish-requests', [T::class, 'publishRequests']);
    Route::post('publish-requests/{requestNo}/approve', [T::class, 'approve'])->where('requestNo', $no);
    Route::post('publish-requests/{requestNo}/reject', [T::class, 'reject'])->where('requestNo', $no);
    Route::get('todo', [T::class, 'todo']);
});

Route::prefix('v1/site-delegate')->middleware([PartnerGateway::class, 'throttle:site-api'])->group(function () use ($no): void {
    Route::get('internal/resolve', [P::class, 'resolve']);
    Route::get('projects', [P::class, 'projects']);
    Route::get('projects/{grantNo}', [P::class, 'project'])->where('grantNo', $no);
    Route::put('projects/{grantNo}/assignees', [P::class, 'assignees'])->where('grantNo', $no);
    Route::post('projects/{grantNo}/leave', [P::class, 'leave'])->where('grantNo', $no);
    Route::post('projects/{grantNo}/publish-requests/{requestNo}/cancel', [P::class, 'cancelRequest'])->where(['grantNo' => $no, 'requestNo' => $no]);
});
