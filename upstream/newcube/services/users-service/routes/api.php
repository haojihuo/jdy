<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\InternalCompanySessionController;
use App\Http\Controllers\MenusController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use App\Http\Controllers\UserCompaniesController;
use App\Http\Controllers\UsersController;
use App\Http\Controllers\WechatAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/auth/sms/send', [AuthController::class, 'sendSms']);
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
    Route::post('/auth/prelogin-session', [AuthController::class, 'preloginSession']);
    Route::post('/auth/companies', [AuthController::class, 'companies']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/wechat/authorize-url', [WechatAuthController::class, 'authorizeUrl'])->middleware(\App\Http\Middleware\Jdy2WeixinOaGate::class); // jdy2-wxbind: gate authorizeUrl
    Route::post('/auth/wechat/openid', [WechatAuthController::class, 'openid']);
    Route::post('/auth/wechat/companies', [WechatAuthController::class, 'loginCompanies']);
    Route::post('/auth/wechat/login', [WechatAuthController::class, 'login']);
    Route::post('/auth/wechat/oa-login', [WechatAuthController::class, 'oaLogin'])->middleware(\App\Http\Middleware\Jdy2WeixinOaGate::class); // jdy2-wxbind: gate oaLogin
    Route::post('/auth/wechat/oa-bindlogin', [WechatAuthController::class, 'oaBindLogin'])->middleware(\App\Http\Middleware\Jdy2WeixinOaGate::class); // jdy2-wxbind: gate oaBindLogin

    // 服务间调用：组织模块聚合平台账号信息（不经 Sanctum）
    Route::get('/users/batch', [UsersController::class, 'batch']);
    Route::get('/users/lookup', [UsersController::class, 'lookup']);
    Route::post('/users/lookup-by-mobiles', [UsersController::class, 'lookupByMobiles']);
    Route::get('/users/search-mobile', [UsersController::class, 'searchByMobile']);
    Route::post('/users/provision-by-mobile', [UsersController::class, 'provisionByMobile']);
    Route::post('/users/provision-by-mobiles', [UsersController::class, 'provisionByMobiles']);
    Route::patch('/users/{id}/mobile', [UsersController::class, 'updateMobile'])->whereNumber('id');
    Route::post('/user-companies/ensure', [UserCompaniesController::class, 'ensure']);
    Route::post('/user-companies/ensure-batch', [UserCompaniesController::class, 'ensureBatch']);
    Route::patch('/user-companies/member-status', [UserCompaniesController::class, 'updateMemberStatus']);
    Route::patch('/user-companies/permission-level', [UserCompaniesController::class, 'updatePermissionLevel']);
    Route::delete('/internal/company-sessions/{companyId}', [InternalCompanySessionController::class, 'destroy'])
        ->whereNumber('companyId');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/wechat/bind', [WechatAuthController::class, 'bind']);
        Route::post('/auth/wechat/unbind', [WechatAuthController::class, 'unbind']);
        Route::post('/auth/wechat/member-bind-ticket', [WechatAuthController::class, 'memberBindTicket']);
        Route::post('/auth/wechat/member-bind-confirm', [WechatAuthController::class, 'memberBindConfirm']);
        Route::get('/auth/wechat/bind/status', [WechatAuthController::class, 'bindStatus']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::get('/auth/memberships', [AuthController::class, 'memberships']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
        Route::post('/auth/create-enterprise', [AuthController::class, 'createEnterprise']);

        Route::get('/users/menu', [MenusController::class, 'index']);
        Route::get('/users', [UsersController::class, 'index']);
        Route::get('/users/{id}', [UsersController::class, 'show']);
        Route::post('/users', [UsersController::class, 'store']);
        Route::put('/users/{id}', [UsersController::class, 'update']);
        Route::delete('/users/{id}', [UsersController::class, 'destroy']);

        Route::get('/role', [RolesController::class, 'index']);
        Route::post('/role', [RolesController::class, 'store']);
        Route::put('/role/{id}', [RolesController::class, 'update']);
        Route::delete('/role/{id}', [RolesController::class, 'destroy']);
        Route::post('/role/batch-delete', [RolesController::class, 'batchDelete']);
    });

    // 联调/验收：租户库 MySQL + Mongo 最小 CRUD 探针；请求头 X-Company-Id
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);

    Route::get('/test/default-user', [UsersController::class, 'defaultUser']);
});
