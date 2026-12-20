<?php

/*
 * E 包路由（契约 §3）：
 *   /api/v1/partner/score/**          企业端 + 伙伴端（me/ 子前缀）
 *   /api/v1/partner/admin/score/**    平台端（platform.admin）
 *   /api/v1/internal/partner/**       内部：scores、eligibility/check、relations/check、renewal-discount、score-facts、score/signals
 */

use App\Modules\Score\Http\Controllers\AdminController as A;
use App\Modules\Score\Http\Controllers\CompanyController as C;
use App\Modules\Score\Http\Controllers\InternalController as I;
use App\Modules\Score\Http\Controllers\PartnerController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/partner/score')->middleware('partner.web')->group(function () {
    // 企业端
    Route::get('reputation/{sid}', [C::class, 'reputation'])->whereNumber('sid');
    Route::get('partners/{sid}/reviews', [C::class, 'partnerReviews'])->whereNumber('sid');
    Route::get('review-tasks', [C::class, 'tasks']);
    Route::get('targets/resolve', [C::class, 'resolve']);
    Route::post('reviews', [C::class, 'createReview']);
    Route::put('reviews/{id}', [C::class, 'updateReview'])->whereNumber('id');
    Route::post('reviews/{id}/append', [C::class, 'appendReview'])->whereNumber('id');
    Route::get('my-reviews', [C::class, 'myReviews']);
    Route::get('complaint-targets', [C::class, 'complaintTargets']);
    Route::post('complaints', [C::class, 'createComplaint']);
    Route::get('complaints', [C::class, 'complaints']);
    Route::get('complaints/{no}', [C::class, 'complaint']);
    Route::post('complaints/{no}/{action}', [C::class, 'complaintAct'])->whereIn('action', ['supplement', 'withdraw', 'mediation-accept']);

    // 伙伴端（summary 给 J 的伙伴中心概览卡）
    Route::get('summary', [P::class, 'summary']);
    Route::prefix('me')->group(function () {
        Route::get('memberships', [P::class, 'memberships']);
        Route::get('score', [P::class, 'score']);
        Route::get('trend', [P::class, 'trend']);
        Route::get('events', [P::class, 'events']);
        Route::get('model', [P::class, 'model']);
        Route::get('tags', [P::class, 'tags']);
        Route::get('reviews', [P::class, 'reviews']);
        Route::post('reviews/{id}/reply', [P::class, 'reply'])->whereNumber('id');
        Route::get('complaints', [P::class, 'complaints']);
        Route::get('complaints/{no}', [P::class, 'complaint']);
        Route::post('complaints/{no}/defense', [P::class, 'defense']);
        Route::get('penalties', [P::class, 'penalties']);
        Route::get('appeals', [P::class, 'appeals']);
        Route::post('appeals', [P::class, 'appeal']);
    });
});

Route::prefix('v1/partner/admin/score')->middleware('partner.admin')->group(function () {
    Route::get('settings', [A::class, 'settings']);
    Route::put('settings', [A::class, 'saveSettings']);

    Route::get('models', [A::class, 'models']);
    Route::post('models/{id}/copy', [A::class, 'copyModel'])->whereNumber('id');
    Route::put('models/{id}', [A::class, 'updateModel'])->whereNumber('id');
    Route::post('models/{id}/simulate', [A::class, 'simulate'])->whereNumber('id');
    Route::post('models/{id}/publish', [A::class, 'publish'])->whereNumber('id');
    Route::post('models/{id}/approve', [A::class, 'approveModel'])->whereNumber('id');

    Route::get('penalty-rules', [A::class, 'rules']);
    Route::put('penalty-rules/{code}', [A::class, 'saveRule']);

    Route::get('tag-defs', [A::class, 'tagDefs']);
    Route::post('tag-defs', [A::class, 'saveTagDef']);
    Route::put('tag-defs/{code}', [A::class, 'saveTagDef']);
    Route::get('partners/{sid}/tags', [A::class, 'partnerTags'])->whereNumber('sid');
    Route::post('partners/{sid}/tags', [A::class, 'grantTag'])->whereNumber('sid');
    Route::delete('partners/{sid}/tags/{id}', [A::class, 'revokeTag'])->whereNumber('sid')->whereNumber('id');

    Route::get('scores', [A::class, 'scores']);
    Route::get('scores/{mid}', [A::class, 'score'])->whereNumber('mid');
    Route::post('recompute', [A::class, 'recompute']);
    Route::post('score-events', [A::class, 'manualEvent']);
    Route::post('score-events/{id}/approve', [A::class, 'approveEvent'])->whereNumber('id');
    Route::post('score-events/{id}/revoke', [A::class, 'revokeEvent'])->whereNumber('id');

    Route::get('complaints', [A::class, 'complaints']);
    Route::post('complaints', [A::class, 'createComplaint']);
    Route::get('complaints/{no}', [A::class, 'complaint']);
    Route::post('complaints/{no}/{action}', [A::class, 'complaintAct'])->whereIn('action', ['accept', 'reject', 'request-defense', 'mediate', 'rule', 'close']);

    Route::get('appeals', [A::class, 'appeals']);
    Route::post('appeals/{no}/decide', [A::class, 'decideAppeal']);

    Route::get('reviews', [A::class, 'reviews']);
    Route::post('reviews/{id}/{action}', [A::class, 'reviewAct'])->whereNumber('id')->whereIn('action', ['hide', 'restore']);

    Route::get('suggestions', [A::class, 'suggestions']);
    Route::post('suggestions/{id}/{action}', [A::class, 'suggestionAct'])->whereNumber('id')->whereIn('action', ['confirm', 'dismiss']);

    Route::get('relations', [A::class, 'relations']);
    Route::post('relations/{id}/{action}', [A::class, 'relationAct'])->whereNumber('id')->whereIn('action', ['confirm', 'clear']);

    Route::get('incident-windows', [A::class, 'incidents']);
    Route::post('incident-windows', [A::class, 'createIncident']);

    Route::get('penalty-bills', [A::class, 'bills']);
    Route::post('penalty-bills', [A::class, 'createBill']);
    Route::post('penalty-bills/{no}/{action}', [A::class, 'billAct'])->whereIn('action', ['approve', 'reject', 'cancel', 'cancel-approve', 'cancel-reject', 'reverse']);
});

Route::prefix('v1/internal/partner')->middleware('partner.internal')->group(function () {
    Route::get('scores', [I::class, 'scores']);
    Route::post('eligibility/check', [I::class, 'eligibility']);
    Route::get('relations/check', [I::class, 'relationCheck']);
    Route::get('renewal-discount', [I::class, 'renewalDiscount']);
    Route::post('score-facts', [I::class, 'facts']);
    Route::post('score/signals', [I::class, 'signals']);
});
