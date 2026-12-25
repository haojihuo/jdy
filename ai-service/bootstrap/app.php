<?php

use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Infrastructure\DeepSeek\DeepSeekException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Newcube\Nacos\Http\Middleware\SetLocaleFromAcceptLanguage;

// 内部口令检查的共用包（XH）。放在这里而不是 providers.php：开了配置缓存时那个文件不执行。包不在就跳过，服务照常启动
if (is_file($guard = dirname(__DIR__, 2).'/packages/jdy-internal-guard/load.php')) {
    require_once $guard;
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(SetLocaleFromAcceptLanguage::class);
        // Y4（契约 24；A4 C7）：平台库里的 AI 额度 / 限流 / SSE 设置覆盖 config（读不到库 = 用 env）
        $middleware->append(\App\Http\Middleware\ApplyAiPlatformSettings::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $isApi = static fn (Request $request): bool => $request->expectsJson() || $request->is('api/*');

        // 业务上的拒绝（409 正在忙 / 同步没完成 SYNC_INCOMPLETE / 422 版本不属于本会话……）都自带回应码，不是故障：
        // 记一条 info，不再按 ERROR 带整段调用栈（越权复查 2026-12-17）
        $exceptions->report(function (StageConflictException $e): bool {
            Log::info('ai.business_refused', ['type' => class_basename($e), 'status' => $e->status, 'message' => mb_substr($e->getMessage(), 0, 80)]);

            return false;
        });

        // 阶段冲突自带状态码：409 正在忙 / 422 上游未确认 / 429 超预算
        $exceptions->render(function (StageConflictException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'code' => 'STAGE_CONFLICT',
                    'message' => $e->getMessage(),
                ], $e->status);
            }
        });

        // 人工提交不合法：把问题清单原样回给前端定位
        $exceptions->render(function (BlueprintValidationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'code' => 'BLUEPRINT_INVALID',
                    'message' => $e->getMessage(),
                    'validation' => $e->validation->toArray(),
                ], 422);
            }
        });

        // 模型没能产出合规结果。502 而不是 500：错在上游，重试有意义
        $exceptions->render(function (GenerationFailedException $e, Request $request) use ($isApi) {
            Log::warning('ai.generation.failed', [
                'stage' => $e->stage->value,
                'transport' => $e->isTransport,
                'message' => $e->getMessage(),
            ]);

            if ($isApi($request)) {
                return response()->json([
                    'code' => 'GENERATION_FAILED',
                    'message' => $e->getMessage(),
                    'stage' => $e->stage->value,
                    'retryable' => true,
                    'validation' => $e->validation?->toArray(),
                ], 502);
            }
        });

        // AI 小工具：自带状态码与错误码（400 输入 / 403 权限 / 404 / 409 未发布 / 503 上游）
        $exceptions->render(function (\App\Tools\Runtime\ToolException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json($e->toResponse(), $e->status);
            }
        });

        // 额度用完 / 套餐不含 AI：执行层（QuotaGuard）抛出来的，和 PlanGate 预检同一种回包
        $exceptions->render(function (\App\Billing\QuotaException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json($e->toResponse(), $e->status);
            }
        });

        // 兜底：DeepSeek 的异常不该带着上游报文原文冒到响应里
        $exceptions->render(function (DeepSeekException $e, Request $request) use ($isApi) {
            Log::error('ai.deepseek.error', [
                'status' => $e->httpStatus,
                'message' => $e->getMessage(),
            ]);

            if ($isApi($request)) {
                return response()->json([
                    'code' => 'DEEPSEEK_ERROR',
                    'message' => __('ai.generation_failed'),
                    'retryable' => $e->retryable,
                ], 502);
            }
        });
    })->create();
