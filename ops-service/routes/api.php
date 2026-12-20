<?php

use App\Http\Controllers\InternalController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\RoleChangeController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\StaffController;
use Illuminate\Support\Facades\Route;

/*
 * ops-service 接口（Y1-权限点.md §7）。前缀 /api（bootstrap/app.php 默认）。
 * 网关把 /api/v1/ops/{me|2fa|staff|roles|permissions|sod|scopes}* 原样转来（X-Ops-Gateway-Token）。
 */
Route::prefix('v1/ops')->middleware('ops.gateway')->group(function (): void {
    Route::get('me', [MeController::class, 'me']);
    Route::get('me/menu-perms', [MeController::class, 'menuPerms']);
    Route::get('me/permissions', [MeController::class, 'permissions']);
    Route::middleware('throttle:ops-2fa')->group(function (): void {
        Route::post('2fa/setup', [MeController::class, 'setup']);
        Route::post('2fa/enable', [MeController::class, 'enable']);
        Route::post('2fa/verify', [MeController::class, 'verify']);
        Route::post('2fa/disable', [MeController::class, 'disable']);
    });

    Route::get('permissions', [RoleController::class, 'permissions']);
    Route::get('sod', [RoleController::class, 'sodRules']);
    Route::post('sod/check', [RoleController::class, 'sodCheck']);
    Route::get('scopes', [RoleController::class, 'scopeDefinitions']);

    Route::get('staff', [StaffController::class, 'index']);
    Route::post('staff', [StaffController::class, 'store']);
    Route::get('staff/{id}', [StaffController::class, 'show'])->whereNumber('id');
    Route::put('staff/{id}', [StaffController::class, 'update'])->whereNumber('id');
    Route::post('staff/{id}/disable', [StaffController::class, 'disable'])->whereNumber('id');
    Route::post('staff/{id}/enable', [StaffController::class, 'enable'])->whereNumber('id');
    Route::post('staff/{id}/leave', [StaffController::class, 'leave'])->whereNumber('id');
    Route::put('staff/{id}/scopes', [StaffController::class, 'scopes'])->whereNumber('id');
    Route::post('staff/{id}/2fa-reset', [StaffController::class, 'resetTwoFactor'])->whereNumber('id');
    Route::post('staff/{id}/roles', [StaffController::class, 'submitRoles'])->whereNumber('id');
    Route::post('staff/{id}/identity', [StaffController::class, 'submitIdentity'])->whereNumber('id');

    Route::get('roles/changes', [RoleChangeController::class, 'index']);
    Route::post('roles/changes/{id}/approve', [RoleChangeController::class, 'approve'])->whereNumber('id');
    Route::post('roles/changes/{id}/reject', [RoleChangeController::class, 'reject'])->whereNumber('id');
    Route::post('roles/changes/{id}/withdraw', [RoleChangeController::class, 'withdraw'])->whereNumber('id');
    Route::get('roles', [RoleController::class, 'index']);
    Route::post('roles', [RoleController::class, 'store']);
    Route::get('roles/{id}', [RoleController::class, 'show'])->whereNumber('id');
    Route::put('roles/{id}', [RoleController::class, 'update'])->whereNumber('id');
    Route::delete('roles/{id}', [RoleController::class, 'destroy'])->whereNumber('id');
});

Route::prefix('v1/internal/ops')->middleware('throttle:ops-internal')->group(function (): void {
    Route::get('staff/resolve', [InternalController::class, 'resolve'])->middleware('ops.internal:gateway');
    Route::middleware('ops.internal:internal')->group(function (): void {
        Route::get('staff/check', [InternalController::class, 'check']);
        Route::post('2fa/check', [InternalController::class, 'twoFactorCheck']);
        Route::get('staff/map', [InternalController::class, 'map']);
    });
});
