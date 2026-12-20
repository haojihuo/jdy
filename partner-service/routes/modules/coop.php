<?php

/*
 * D 包路由（契约 §3）：
 *   /api/v1/partner/coop/**          企业端 + 伙伴端（partner/ 子前缀）+ 对话 + 平台客服
 *   /api/v1/partner/admin/coop/**    平台端（platform.admin）
 *   /api/v1/internal/partner/**      内部（internal.token）：relations、coop/*
 * routes/api.php 由 Laravel 自动加 /api 前缀，所以这里从 v1 写起。
 */

use App\Modules\Coop\CoopServiceProvider;
use App\Modules\Coop\Http\Controllers\AdminController as A;
use App\Modules\Coop\Http\Controllers\CompanyController as C;
use App\Modules\Coop\Http\Controllers\InternalController as I;
use App\Modules\Coop\Http\Controllers\PartnerController as P;
use Illuminate\Support\Facades\Route;

// 兜底：A 若还没自动注册各模块的 ServiceProvider，这里补一次（幂等）
CoopServiceProvider::ensureRegistered();

Route::prefix('v1/partner/coop')->middleware('gateway.token')->group(function () {
    // 名录（全员可看）
    Route::get('directory/dicts', [C::class, 'dicts']);
    Route::get('directory/partners', [C::class, 'partners']);
    Route::get('directory/partners/{sid}', [C::class, 'partner'])->whereNumber('sid');

    // 需求单与合作（企业侧）
    Route::get('demands', [C::class, 'demands']);
    Route::post('demands', [C::class, 'createDemand']);
    Route::post('demands/{id}/submit', [C::class, 'submitDemand'])->whereNumber('id');
    Route::post('demands/{id}/close', [C::class, 'closeDemand'])->whereNumber('id');
    Route::get('cooperations', [C::class, 'cooperations']);
    Route::get('cooperations/{id}', [C::class, 'cooperation'])->whereNumber('id');
    Route::post('cooperations/{id}/{action}', [C::class, 'act'])->whereNumber('id')->whereIn('action', ['withdraw', 'supply-info', 'confirm', 'decline', 'end', 'dispute', 'contracts']);
    Route::post('contracts/{id}/confirm', [C::class, 'confirmContract'])->whereNumber('id');
    Route::get('outreaches', [C::class, 'outreaches']);
    Route::post('outreaches/{id}/{action}', [C::class, 'outreachAct'])->whereNumber('id')->whereIn('action', ['intent', 'decline', 'block']);
    Route::get('preferences', [C::class, 'prefs']);
    Route::put('preferences', [C::class, 'savePrefs']);
    Route::post('preferences/verify-email', [C::class, 'verifyPrefsEmail']);
    Route::post('email/verify', [C::class, 'confirmEmail']);
    Route::get('blocks', [C::class, 'blocks']);
    Route::post('blocks', [C::class, 'block']);
    Route::delete('blocks/{sid}', [C::class, 'unblock'])->whereNumber('sid');
    Route::post('reports', [C::class, 'report']);

    // 对话（双方共用）
    Route::get('chat/conversations', [C::class, 'conversations']);
    Route::get('chat/conversations/{id}/messages', [C::class, 'messages'])->whereNumber('id');
    Route::post('chat/conversations/{id}/messages', [C::class, 'send'])->whereNumber('id');
    Route::post('chat/conversations/{id}/read', [C::class, 'read'])->whereNumber('id');
    Route::get('chat/unread-count', [C::class, 'unread']);

    // 平台客服处理分给自己的新客线索
    Route::get('staff/nc-leads', [C::class, 'staffLeads']);
    Route::post('staff/nc-leads/{id}/followups', [C::class, 'staffFollowup'])->whereNumber('id');
    Route::post('staff/nc-leads/{id}/convert', [C::class, 'staffConvert'])->whereNumber('id');

    // 伙伴端
    Route::prefix('partner')->group(function () {
        Route::get('profile', [P::class, 'profile']);
        Route::put('profile/free', [P::class, 'saveFree']);
        Route::put('profile/draft', [P::class, 'saveDraft']);
        Route::post('profile/submit', [P::class, 'submit']);
        Route::post('profile/verify-email', [P::class, 'verifyEmail']);
        Route::get('profile/preview', [P::class, 'preview']);
        Route::get('listing-status', [P::class, 'listingStatus']);
        Route::get('cooperations', [P::class, 'cooperations']);
        Route::get('cooperations/{id}', [P::class, 'cooperation'])->whereNumber('id');
        Route::post('cooperations/{id}/{action}', [P::class, 'act'])->whereNumber('id')->whereIn('action', ['accept', 'reject', 'need-info', 'withdraw', 'end', 'dispute', 'contracts']);
        Route::post('contracts/{id}/confirm', [P::class, 'confirmContract'])->whereNumber('id');
        Route::get('pool/leads', [P::class, 'poolLeads']);
        Route::get('pool/claims', [P::class, 'poolClaims']);
        Route::post('pool/leads/{id}/claim', [P::class, 'claim'])->whereNumber('id');
        Route::post('pool/claims/{id}/release', [P::class, 'release'])->whereNumber('id');
        Route::get('companies/search', [P::class, 'searchCompanies']);
        Route::get('outreaches', [P::class, 'outreaches']);
        Route::post('outreaches', [P::class, 'sendOutreach']);
        Route::post('outreaches/{id}/apply', [P::class, 'apply'])->whereNumber('id');
        Route::get('nc-leads', [P::class, 'ncLeads']);
        Route::post('nc-leads/{id}/followups', [P::class, 'ncFollowup'])->whereNumber('id');
        Route::get('blocks', [P::class, 'blocks']);
        Route::post('blocks', [P::class, 'block']);
        Route::delete('blocks/{id}', [P::class, 'unblock'])->whereNumber('id');
        Route::post('reports', [P::class, 'report']);
    });
});

Route::prefix('v1/partner/admin/coop')->middleware(['gateway.token', 'platform.admin'])->group(function () {
    Route::get('config', [A::class, 'config']);
    Route::put('config', [A::class, 'saveConfig']);
    Route::get('dicts', [A::class, 'dicts']);
    Route::post('dicts', [A::class, 'saveDict']);
    Route::put('dicts/{id}', [A::class, 'saveDict'])->whereNumber('id');
    Route::delete('dicts/{id}', [A::class, 'deleteDict'])->whereNumber('id');
    Route::get('sensitive-words', [A::class, 'words']);
    Route::post('sensitive-words', [A::class, 'saveWord']);
    Route::put('sensitive-words/{id}', [A::class, 'saveWord'])->whereNumber('id');
    Route::delete('sensitive-words/{id}', [A::class, 'deleteWord'])->whereNumber('id');

    Route::get('profile-reviews', [A::class, 'reviews']);
    Route::get('profile-reviews/{id}', [A::class, 'review'])->whereNumber('id');
    Route::post('profile-reviews/{id}/{action}', [A::class, 'decide'])->whereNumber('id')->whereIn('action', ['approve', 'reject']);
    Route::get('listings', [A::class, 'listings']);
    Route::post('directory/recompute', [A::class, 'recompute']);
    Route::get('promotions', [A::class, 'promotions']);
    Route::post('promotions', [A::class, 'savePromotion']);
    Route::delete('promotions/{id}', [A::class, 'deletePromotion'])->whereNumber('id');
    Route::get('holds', [A::class, 'holds']);
    Route::post('holds/{id}/lift', [A::class, 'liftHold'])->whereNumber('id');

    Route::get('cooperations', [A::class, 'cooperations']);
    Route::get('cooperations/{id}', [A::class, 'cooperation'])->whereNumber('id');
    Route::post('cooperations/{id}/{action}', [A::class, 'coopAct'])->whereNumber('id')->whereIn('action', ['freeze', 'unfreeze', 'resolve-dispute']);
    Route::get('reports', [A::class, 'reports']);
    Route::post('reports/{id}/resolve', [A::class, 'resolveReport'])->whereNumber('id');
    Route::get('conversations/{id}', [A::class, 'conversation'])->whereNumber('id');

    Route::get('pool/leads', [A::class, 'poolLeads']);
    Route::post('pool/leads/{id}/assign', [A::class, 'poolAssign'])->whereNumber('id');
    Route::get('nc-leads', [A::class, 'ncLeads']);
    Route::post('nc-leads/scan', [A::class, 'ncScan']);
    Route::post('nc-leads/{id}/assign', [A::class, 'ncAssign'])->whereNumber('id');
    Route::post('nc-leads/{id}/convert', [A::class, 'ncConvert'])->whereNumber('id');
    Route::get('nc-stats', [A::class, 'ncStats']);
    Route::get('staff', [A::class, 'staff']);
    Route::post('staff', [A::class, 'saveStaff']);
    Route::put('staff/{id}', [A::class, 'saveStaff'])->whereNumber('id');
    Route::delete('staff/{id}', [A::class, 'deleteStaff'])->whereNumber('id');
});

Route::prefix('v1/internal/partner')->middleware('internal.token')->group(function () {
    Route::get('relations', [I::class, 'relations']);
    Route::get('coop/cooperations/{id}', [I::class, 'cooperation'])->whereNumber('id');
    Route::post('coop/freeze', [I::class, 'freeze']);
    Route::post('coop/unfreeze', [I::class, 'unfreeze']);
    Route::post('coop/end', [I::class, 'end']);
    Route::post('coop/listing/recompute', [I::class, 'recompute']);
    Route::get('coop/file-access', [I::class, 'fileAccess']);
    Route::get('coop/obligations', [I::class, 'obligations']);
    Route::post('coop/exit-requested', [I::class, 'exitRequested']);
});
