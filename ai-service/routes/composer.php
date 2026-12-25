<?php

/*
 * E4：工作台输入框的「/」菜单和「@」选人。由 routes/api.php 末尾 require（已在 /api 前缀下），要排在所有业务路由后面。
 * GET 不占 AI 额度；approver-fix 是程序改，不调模型、不扣点。
 */

use App\Domain\Composer\Http\ComposerController;
use App\Domain\Composer\Http\MentionGate;
use App\Domain\CubeBuild\Http\BoundSessionGuard;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, BoundSessionGuard::class, PlanGate::class])->group(function () {
    Route::get('/composer/menu', [ComposerController::class, 'startMenu']);
    Route::get('/composer/people', [ComposerController::class, 'people']);
    Route::get('/sessions/{session}/composer/menu', [ComposerController::class, 'menu'])->whereNumber('session');
    Route::get('/sessions/{session}/composer/mentions', [ComposerController::class, 'mentions'])->whereNumber('session');
    Route::post('/sessions/{session}/composer/approver-fix', [ComposerController::class, 'approverFix'])->whereNumber('session');
});

/*
 * 已有的说话 / 发布接口加一道关（值 = 那句话的参数名，publish = 发布前核实审批人）。
 * 写在这里不去改 api.php 里那几行；MentionGateTest 会核对每一条都挂上了。以后新加能发布的接口，也要登记在这里。
 */
$gates = [
    'sessions' => 'intent_text',
    'sessions/{session}/chat' => 'text',
    'sessions/{session}/clarify' => 'supplement',
    'sessions/{session}/proposals/{proposal}/refine' => 'text',
    'sessions/{session}/publish' => 'publish',
    'sessions/{session}/sync' => 'publish',
    'sessions/{session}/import' => 'publish',
];
foreach (Route::getRoutes()->getRoutes() as $route) {
    foreach ($gates as $uri => $field) {
        if (str_ends_with($route->uri(), 'v1/ai/'.$uri) && in_array('POST', $route->methods(), true)) {
            $route->middleware(MentionGate::class.':'.$field);
        }
    }
}
