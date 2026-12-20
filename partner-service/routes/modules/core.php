<?php

/*
 * A 包（Core）路由。routes/api.php 已带 /api 前缀，这里从 v1 写起。
 *   /api/v1/partner/**              企业端 / 伙伴端（partner.web：网关令牌 + 伙伴上下文）
 *   /api/v1/partner/admin/**        平台端（partner.admin：再要求平台管理员）
 *   /api/v1/internal/partner/**     服务间（partner.internal：内部令牌，网关不转发）
 * 数字 id 一律 whereNumber，避免吃掉其他模块的同前缀路径（如 partner/coop/**）。
 */

use App\Modules\Core\Http\Controllers\Admin\CatalogAdminController as Cat;
use App\Modules\Core\Http\Controllers\Admin\PartnerAdminController as Adm;
use App\Modules\Core\Http\Controllers\FileController;
use App\Modules\Core\Http\Controllers\InboxController;
use App\Modules\Core\Http\Controllers\InternalController as In;
use App\Modules\Core\Http\Controllers\LaunchController;
use App\Modules\Core\Http\Controllers\MembershipController as M;
use App\Modules\Core\Http\Controllers\PartnerController;
use App\Modules\Core\Http\Controllers\TeamController;
use App\Modules\Core\Http\Controllers\Admin\TierAdminController as Tier;
use App\Modules\Core\Http\Controllers\TierController;
use App\Modules\Core\Http\Controllers\TierInternalController;
use App\Modules\Core\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

// 上线准备（product/32 C1）：网关 /ops/launch 专用；不在 /partner/* 下面，通用转发够不着
Route::prefix('v1/launch')->middleware(['gateway.token', 'platform.admin', 'throttle:partner-api'])->group(function () {
    Route::get('/', [LaunchController::class, 'index']);
    Route::match(['post', 'delete'], '/reviewer', [LaunchController::class, 'reviewer']);
    Route::put('/{item}', [LaunchController::class, 'save'])->where('item', 'MAIL|TEST_COMPANY');
    Route::post('/{item}/{action}', [LaunchController::class, 'act'])->where('item', 'MAIL|TEST_COMPANY')->where('action', 'test|disable');
});

Route::prefix('v1/partner')->middleware('partner.web')->group(function () {
    Route::get('me', [PartnerController::class, 'me']);
    Route::get('role-types', [PartnerController::class, 'roleTypes']);
    Route::get('plans', [PartnerController::class, 'plans']);
    // V2 合作等级（product/20）
    Route::get('tier-catalog', [TierController::class, 'catalog']);
    Route::get('tier', [TierController::class, 'show']);

    Route::get('memberships', [M::class, 'index']);
    Route::post('memberships', [M::class, 'store']);
    Route::prefix('memberships/{id}')->whereNumber('id')->group(function () {
        Route::get('/', [M::class, 'show']);
        Route::post('withdraw', [M::class, 'withdraw']);
        Route::post('pay', [M::class, 'pay']);
        Route::post('renew', [M::class, 'renew']);
        Route::get('upgrade-quote', [M::class, 'upgradeQuote']);
        Route::post('upgrade', [M::class, 'upgrade']);
        Route::post('downgrade', [M::class, 'downgrade']);
        Route::post('cancel-change', [M::class, 'cancelChange']);
        Route::put('auto-renew', [M::class, 'autoRenew']);
        Route::post('exit', [M::class, 'exit']);
        Route::get('gifts', [M::class, 'gifts']);
        Route::get('events', [M::class, 'events']);
    });
    Route::get('gifts', [M::class, 'allGifts']);

    Route::get('wallets', [WalletController::class, 'index']);
    Route::get('wallets/penalties', [WalletController::class, 'penalties']);
    Route::post('wallets/{code}/topup', [WalletController::class, 'topup'])->where('code', '[A-Z_]{2,32}');

    Route::get('todos', [InboxController::class, 'todos']);
    Route::post('todos/{id}/done', [InboxController::class, 'doneTodo'])->whereNumber('id');
    Route::get('notifications', [InboxController::class, 'notifications']);
    Route::post('notifications/{id}/read', [InboxController::class, 'readNotification'])->whereNumber('id');

    Route::get('team', [TeamController::class, 'index']);
    Route::post('team', [TeamController::class, 'store']);
    Route::put('team/{userId}', [TeamController::class, 'update'])->whereNumber('userId');
    Route::delete('team/{userId}', [TeamController::class, 'destroy'])->whereNumber('userId');

    Route::post('files', [FileController::class, 'store']);
    Route::get('files/{id}', [FileController::class, 'show'])->whereNumber('id');
});

Route::prefix('v1/partner/admin')->middleware('partner.admin')->group(function () {
    Route::get('capabilities', [Cat::class, 'capabilities']);
    Route::get('entitlement-keys', [Cat::class, 'entitlementKeys']);

    Route::get('role-types', [Cat::class, 'roleTypes']);
    Route::post('role-types', [Cat::class, 'createRoleType']);
    Route::get('role-types/{id}', [Cat::class, 'roleType'])->whereNumber('id');
    Route::put('role-types/{id}', [Cat::class, 'updateRoleType'])->whereNumber('id');
    Route::get('role-types/{id}/publish-impact', [Cat::class, 'publishImpact'])->whereNumber('id');
    Route::post('role-types/{id}/publish', [Cat::class, 'publishRoleType'])->whereNumber('id');
    Route::post('role-types/{id}/offline', [Cat::class, 'offlineRoleType'])->whereNumber('id');
    Route::put('role-types/{id}/relations', [Cat::class, 'relations'])->whereNumber('id');

    Route::get('plans', [Cat::class, 'plansIndex']);
    Route::post('plans', [Cat::class, 'createPlan']);
    Route::get('plans/{id}', [Cat::class, 'plan'])->whereNumber('id');
    Route::put('plans/{id}', [Cat::class, 'updatePlan'])->whereNumber('id');
    Route::post('plans/{id}/publish', [Cat::class, 'publishPlan'])->whereNumber('id');
    Route::post('plans/{id}/offline', [Cat::class, 'offlinePlan'])->whereNumber('id');

    Route::get('gift-bundles', [Cat::class, 'giftBundles']);
    Route::post('gift-bundles', [Cat::class, 'saveGiftBundle']);
    Route::put('gift-bundles/{id}', [Cat::class, 'saveGiftBundle'])->whereNumber('id');

    Route::get('notify-templates', [Cat::class, 'notifyTemplates']);
    Route::put('notify-templates/{event}', [Cat::class, 'updateNotifyTemplate'])->where('event', '[a-z0-9_.]+');

    Route::get('subjects', [Adm::class, 'subjects']);
    Route::get('subjects/{id}', [Adm::class, 'subjectDetail'])->whereNumber('id');
    Route::prefix('memberships/{id}')->whereNumber('id')->group(function () {
        Route::post('flags', [Adm::class, 'flag']);
        Route::post('extend', [Adm::class, 'extend']);
        Route::post('deactivate', [Adm::class, 'deactivate']);
        Route::post('restore', [Adm::class, 'restore']);
        Route::post('assign-plan', [Adm::class, 'assignPlan']);
        Route::post('force-exit', [Adm::class, 'forceExit']);
        Route::post('freeze', [Adm::class, 'freeze']);
        Route::post('unfreeze', [Adm::class, 'unfreeze']);
    });

    Route::get('admin-requests', [Adm::class, 'adminRequests']);
    Route::post('admin-requests/{id}/approve', [Adm::class, 'approve'])->whereNumber('id');
    Route::post('admin-requests/{id}/reject', [Adm::class, 'reject'])->whereNumber('id');
    // J 前端用的名字（同一套双人审核单）
    Route::get('reviews', [Adm::class, 'adminRequests']);
    Route::post('reviews/{id}/approve', [Adm::class, 'approve'])->whereNumber('id');
    Route::post('reviews/{id}/reject', [Adm::class, 'reject'])->whereNumber('id');
    Route::get('reports/{kind}', [Adm::class, 'reports'])->where('kind', '[a-z_]+');
    Route::get('lifecycle/board', [Adm::class, 'board']);
    Route::get('audit-logs', [Adm::class, 'auditLogs']);
    Route::get('todos', [Adm::class, 'todos']);

    // V2 合作等级与手工指定（product/20 V6）
    Route::get('tiers', [Tier::class, 'index']);
    Route::get('tiers/versions', [Tier::class, 'versions']);
    Route::put('tiers/{code}', [Tier::class, 'update'])->where('code', '[A-Za-z_]{2,16}');
    Route::get('tier-partners', [Tier::class, 'partners']);
    Route::get('tier-partners/{subjectId}', [Tier::class, 'partner'])->whereNumber('subjectId');
    Route::post('tier-partners/{subjectId}/assign', [Tier::class, 'assign'])->whereNumber('subjectId');
    Route::post('tier-partners/{subjectId}/evaluate', [Tier::class, 'evaluate'])->whereNumber('subjectId');
    Route::get('tier-requests', [Tier::class, 'requestsIndex']);
});

Route::prefix('v1/internal/partner')->middleware('partner.internal')->group(function () {
    Route::post('events', [In::class, 'events']);
    Route::get('menu-context', [In::class, 'menuContext']);
    Route::post('activity', [In::class, 'activity']);
    Route::get('entitlements/{companyId}', [In::class, 'entitlements'])->whereNumber('companyId');
    Route::post('check', [In::class, 'check']);
    Route::post('acquire', [In::class, 'acquire']);
    Route::post('release', [In::class, 'release']);
    Route::post('obligations', [In::class, 'registerObligation']);
    Route::post('obligations/{id}/resolve', [In::class, 'resolveObligation'])->whereNumber('id');
    Route::post('holds', [In::class, 'holds']);
    // V2：billing（N2 推广佣金）计提时读等级与比例
    Route::get('tiers/at', [TierInternalController::class, 'at']);
    Route::get('tiers/subjects/{subjectId}', [TierInternalController::class, 'subject'])->whereNumber('subjectId');
});

// X1（R1 P1-5）：billing 支付结果回调只认 billing 的回调专用口令（不认公共内部口令）；收到后还要回查 billing 订单才履约
Route::post('v1/internal/partner/billing-callback', [In::class, 'billingCallback'])->middleware(['internal.token:billing-callback', 'throttle:partner-internal']);
