<?php

/*
 * MB · Discovery 路由（契约 §3）：
 *   /api/v1/market/{home, categories, search, topics, recommend, reviews, qa, notify-me}/**   企业端（登录用户）
 *   /api/v1/market/partner/{reviews, hot-terms, stats}/**                                     伙伴中心
 *   /api/v1/market/admin/{slots, topics, search, feedback}/**                                 平台运营
 * 问答挂 feature:qa（关着时写 403 FEATURE_DISABLED，读照常）。
 */

use App\Modules\Discovery\Http\Controllers\AdminDiscoveryController as A;
use App\Modules\Discovery\Http\Controllers\DiscoveryController as D;
use App\Modules\Discovery\Http\Controllers\PartnerDiscoveryController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::get('home', [D::class, 'home']);
    Route::get('categories', [D::class, 'categories']);
    Route::get('search', [D::class, 'search']);
    Route::get('search/suggest', [D::class, 'suggest']);
    Route::get('search/count', [D::class, 'count']);
    Route::get('topics', [D::class, 'topics']);
    Route::get('topics/{code}', [D::class, 'topic'])->where('code', '[a-z0-9-]+');
    Route::get('recommend', [D::class, 'recommend']);
    Route::get('reviews', [D::class, 'reviews']);
    Route::get('reviews/eligibility', [D::class, 'eligibility']);
    Route::post('reviews', [D::class, 'createReview']);
    Route::post('reviews/{id}/append', [D::class, 'appendReview'])->whereNumber('id');
    Route::post('reviews/{id}/helpful', [D::class, 'helpful'])->whereNumber('id');
    Route::get('notify-me', [D::class, 'notifyList']);
    Route::post('notify-me', [D::class, 'notifyCreate']);
    Route::delete('notify-me/{id}', [D::class, 'notifyCancel'])->whereNumber('id');
});

Route::prefix('v1/market/qa')->middleware(['market.web', 'feature:qa'])->group(function () {
    Route::get('/', [D::class, 'questions']);
    Route::post('/', [D::class, 'ask']);
    Route::post('{id}/answers', [D::class, 'answer'])->whereNumber('id');
});

Route::prefix('v1/market/partner')->middleware('market.web')->group(function () {
    Route::get('reviews', [P::class, 'reviews']);
    Route::post('reviews/{id}/reply', [P::class, 'reply'])->whereNumber('id');
    Route::post('reviews/{id}/report', [P::class, 'report'])->whereNumber('id');
    Route::get('questions', [P::class, 'questions']); // MKI：我商品下的问答（48 小时内回答）
    Route::get('hot-terms', [P::class, 'hotTerms']);
    Route::get('stats', [P::class, 'stats']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('slots', [A::class, 'slots']);
    Route::post('slots', [A::class, 'saveSlot']);
    Route::put('slots/{id}', [A::class, 'saveSlot'])->whereNumber('id');
    Route::delete('slots/{id}', [A::class, 'deleteSlot'])->whereNumber('id');
    Route::get('topics', [A::class, 'topics']);
    Route::post('topics', [A::class, 'saveTopic']);
    Route::get('topics/{id}', [A::class, 'topic'])->whereNumber('id');
    Route::put('topics/{id}', [A::class, 'saveTopic'])->whereNumber('id');
    Route::post('topics/{id}/status', [A::class, 'topicStatus'])->whereNumber('id');
    Route::get('search/synonyms', [A::class, 'synonyms']);
    Route::post('search/synonyms', [A::class, 'saveSynonym']);
    Route::put('search/synonyms/{id}', [A::class, 'saveSynonym'])->whereNumber('id');
    Route::delete('search/synonyms/{id}', [A::class, 'deleteSynonym'])->whereNumber('id');
    Route::get('search/terms', [A::class, 'terms']);
    Route::get('search/rank-weights', [A::class, 'weights']);
    Route::put('search/rank-weights', [A::class, 'saveWeights']);
    Route::post('search/reindex', [A::class, 'reindex']);
    Route::get('feedback/reviews', [A::class, 'feedbackReviews']);
    Route::post('feedback/reviews/{id}/moderate', [A::class, 'moderateReview'])->whereNumber('id');
    Route::post('feedback/reviews/{id}/reply', [A::class, 'replyReview'])->whereNumber('id');
    Route::get('feedback/reports', [A::class, 'reports']);
    Route::post('feedback/reports/{id}/decide', [A::class, 'decideReport'])->whereNumber('id');
    Route::get('feedback/questions', [A::class, 'feedbackQuestions']);
    Route::post('feedback/questions/{id}/moderate', [A::class, 'moderateQuestion'])->whereNumber('id');
});
