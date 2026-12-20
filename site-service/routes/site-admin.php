<?php

use App\SiteAdmin\Http\SiteAdminController as A;
use App\SiteContent\Http\TenantContentController as C;
use App\SiteSafety\Http\SafetyAdminController as S;
use Illuminate\Support\Facades\Route;

/*
 * S5 · 平台后台 + 内容开通 + 内容安全（S1-接口 §7：routes/site-*.php 由 routes/api.php 自动 require，前缀写全）。
 * 网关细分权限点见 overlay/newcube/backend/config/jdy2_ops_perm.php 的 website-admin 行。
 */

Route::prefix('v1/website-admin')->middleware(['site.platform'])->group(function (): void {
    Route::get('overview', [A::class, 'overview']);
    Route::get('sites', [A::class, 'sites']);
    Route::get('sites/{site}', [A::class, 'show'])->whereNumber('site');
    Route::get('sites/{site}/preview', [A::class, 'preview'])->whereNumber('site');

    // 下线 / 恢复（L3 双审，X4 同形）
    Route::post('sites/{site}/status-changes', [A::class, 'submitStatus'])->whereNumber('site');
    Route::get('status-changes/changes', [A::class, 'statusChanges']);
    Route::post('status-changes/changes/{change}/approve', [A::class, 'approveStatus'])->whereNumber('change');
    Route::post('status-changes/changes/{change}/reject', [A::class, 'rejectStatus'])->whereNumber('change');
    Route::post('status-changes/changes/{change}/withdraw', [A::class, 'withdrawStatus'])->whereNumber('change');

    // 代客调整（客户授权 + 2FA）
    Route::get('sites/{site}/assist', [A::class, 'assistInfo'])->whereNumber('site');
    Route::get('sites/{site}/assist/config', [A::class, 'assistConfig'])->whereNumber('site');
    Route::put('sites/{site}/assist/config', [A::class, 'assistSave'])->whereNumber('site');

    // 主题 / 区块 / 行业起稿模板（只读）
    Route::get('library/themes', [A::class, 'themes']);
    Route::get('library/sections', [A::class, 'sections']);
    Route::get('library/sections/{type}', [A::class, 'section'])->where('type', '[a-z][a-z0-9_]{1,40}');
    Route::get('library/preview', [A::class, 'libraryPreview']);
    Route::get('library/industries', [A::class, 'industries']);
    Route::get('library/industries/{code}', [A::class, 'industry'])->where('code', '[a-z][a-z0-9_-]{0,40}');

    // 内容安全
    Route::get('safety/reviews', [S::class, 'reviews']);
    Route::get('safety/reviews/{review}', [S::class, 'review'])->whereNumber('review');
    Route::post('safety/reviews/{review}/approve', [S::class, 'approve'])->whereNumber('review');
    Route::post('safety/reviews/{review}/reject', [S::class, 'reject'])->whereNumber('review');
    Route::get('safety/words', [S::class, 'words']);
    Route::post('safety/words', [S::class, 'addWords']);
    Route::put('safety/words/{word}', [S::class, 'updateWord'])->whereNumber('word');
    Route::delete('safety/words/{word}', [S::class, 'deleteWord'])->whereNumber('word');
    Route::get('safety/domains', [S::class, 'domains']);
    Route::post('safety/domains', [S::class, 'addDomain']);
    Route::delete('safety/domains/{domain}', [S::class, 'deleteDomain'])->whereNumber('domain');
    Route::post('safety/check', [S::class, 'check']);
});

Route::prefix('v1/website')->middleware(['site.tenant'])->group(function (): void {
    Route::get('content/forms', [C::class, 'forms']);
    Route::get('content/candidates', [C::class, 'candidates']);
    Route::post('content/provision', [C::class, 'provision'])->middleware('site.feature');
    Route::put('content/forms/{kind}', [C::class, 'bind'])->where('kind', '[a-z]{2,16}')->middleware('site.feature');
    Route::get('review', [C::class, 'review']);
});
