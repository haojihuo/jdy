<?php

/*
 * 平台后台第二波 X4（契约 product/23；A4 §2.5 C3）：AI 内容库平台入口。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 业务接口分组与 api.php 第 2 组一致：RequireGatewayToken → AiAccessControl → PlanGate；控制器里再判「平台企业 + AI 管理员」。
 * 网关 /api/v1/ai-generator/platform-content* 由 Jdy2PlatformRouteGuard 要求 need platform_admin。
 * PlanGate：整组登记为 FREE（试跑的点数记平台企业、不判额，由控制器限频，同模型探测）。
 */

use App\Domain\PlatformContent\Http\ExpertsUsageController;
use App\Domain\PlatformContent\Http\PatternsController;
use App\Domain\PlatformContent\Http\PromptsController;
use App\Domain\PlatformContent\PromptSlots;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai/platform-content')->middleware([RequireGatewayToken::class, AiAccessControl::class, PlanGate::class])->group(function () {
    $slot = PromptSlots::routePattern();

    // 提示词库：通用双审同形接口（必须排在 {slot} 之前）
    Route::get('/prompts', [PromptsController::class, 'index']);
    Route::get('/prompts/changes', [PromptsController::class, 'changes']);
    Route::post('/prompts/changes/{change}/approve', [PromptsController::class, 'approve'])->whereNumber('change');
    Route::post('/prompts/changes/{change}/reject', [PromptsController::class, 'reject'])->whereNumber('change');
    Route::post('/prompts/changes/{change}/withdraw', [PromptsController::class, 'withdraw'])->whereNumber('change');

    Route::get('/prompts/{slot}', [PromptsController::class, 'show'])->where('slot', $slot);
    Route::get('/prompts/{slot}/effective', [PromptsController::class, 'effective'])->where('slot', $slot);
    Route::post('/prompts/{slot}/versions', [PromptsController::class, 'store'])->where('slot', $slot);
    Route::put('/prompts/{slot}/versions/{version}', [PromptsController::class, 'update'])->where('slot', $slot)->whereNumber('version');
    Route::delete('/prompts/{slot}/versions/{version}', [PromptsController::class, 'destroy'])->where('slot', $slot)->whereNumber('version');
    Route::post('/prompts/{slot}/versions/{version}/publish', [PromptsController::class, 'publish'])->where('slot', $slot)->whereNumber('version');
    Route::post('/prompts/{slot}/try-run', [PromptsController::class, 'tryRun'])->where('slot', $slot);
    Route::post('/prompts/{slot}/rollback', [PromptsController::class, 'rollback'])->where('slot', $slot);

    // 模式库
    Route::get('/patterns', [PatternsController::class, 'index']);
    Route::post('/patterns/validate', [PatternsController::class, 'validateOnly']);
    Route::post('/patterns', [PatternsController::class, 'store']);
    Route::put('/patterns/{pattern}', [PatternsController::class, 'update'])->whereNumber('pattern');
    Route::delete('/patterns/{pattern}', [PatternsController::class, 'destroy'])->whereNumber('pattern');
    Route::post('/patterns/{pattern}/reset-builtin', [PatternsController::class, 'resetBuiltin'])->whereNumber('pattern');

    // 行业专家：用量统计（编辑 / 编译 / 激活 / 命中测试走原 experts/*）
    Route::get('/experts/usage', [ExpertsUsageController::class, 'usage']);
});

/*
 * 平台后台第三波 Y4（契约 24；A4 C7 / C8）：AI 额度与限流（sys-ai-quota）、小工具模板库与自动绑定规则（sys-ai-tools）。
 * 同一组中间件与网关守卫（ai-generator/platform-content*）；控制器里判平台企业 + AI 管理员；写操作 L2（原因 + 确认）。
 */
Route::prefix('v1/ai/platform-content')->middleware([RequireGatewayToken::class, AiAccessControl::class, PlanGate::class])->group(function () {
    $tplKey = \App\Domain\PlatformTools\ToolTemplateAdminService::KEY_PATTERN;

    Route::get('/settings', [\App\Domain\PlatformSettings\Http\SettingsController::class, 'index']);
    Route::put('/settings', [\App\Domain\PlatformSettings\Http\SettingsController::class, 'update']);

    Route::get('/tool-templates', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'templates']);
    Route::post('/tool-templates/validate', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'validateTemplate']);
    Route::post('/tool-templates', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'createTemplate']);
    Route::get('/tool-templates/{key}', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'showTemplate'])->where('key', $tplKey);
    Route::put('/tool-templates/{key}', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'reviseTemplate'])->where('key', $tplKey);
    Route::post('/tool-templates/{key}/retire', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'retireTemplate'])->where('key', $tplKey);
    Route::post('/tool-templates/{key}/restore', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'restoreTemplate'])->where('key', $tplKey);
    Route::post('/tool-templates/{key}/reset-builtin', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'resetTemplate'])->where('key', $tplKey);

    Route::get('/bind-rules', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'rules']);
    Route::post('/bind-rules/preview', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'previewRule']);
    Route::post('/bind-rules', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'createRule']);
    Route::put('/bind-rules/{rule}', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'updateRule'])->whereNumber('rule');
    Route::delete('/bind-rules/{rule}', [\App\Domain\PlatformTools\Http\ToolLibraryController::class, 'deleteRule'])->whereNumber('rule');
});
