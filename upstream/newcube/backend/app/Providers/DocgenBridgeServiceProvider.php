<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\DocgenBridgeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 单据生成微服务（docgen-service，127.0.0.1:9223）接入 5174 网关（overlay 新增文件）。
 * 由 AiBridgeServiceProvider::register() 顺带 $this->app->register()，providers.php 不加新锚点。
 *
 *   /api/v1/docgen/*  → docgen-service /api/v1/docgen/*
 *
 * 只有登录用户能到：走网关既有的鉴权中间件（和问卷、AI 的转发同一组），企业号、用户号由网关按登录状态盖上。
 * 没有公开入口。
 *
 * 配置来自 .env（经 config/jdy2_bridge.php 读取再并进 atomic.*，兼容 config:cache）：
 *   ATOMIC_DOCGEN_URL=http://127.0.0.1:9223
 *   DOCGEN_GATEWAY_TOKEN=<网关 → docgen 的入站口令，和 docgen-service .env 的同名键同值>
 *   DOCGEN_INTERNAL_TOKEN=<旧的共用口令；DOCGEN_GATEWAY_TOKEN 没配时回退用它。两个都为空时转发一律 503>
 *   （口令的读取和回退在 config/jdy2_guard.php 的 docgen_gateway_token，控制器从那里取）
 */
class DocgenBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 值来自 config/jdy2_bridge.php（那里读 .env）；这里只并进 config('atomic.*')，config:cache 之后照样生效
        \App\Support\Jdy2\BridgeConfig::mergeIntoAtomic($this->app, [
            'docgen_url' => 'http://127.0.0.1:9223',
            'docgen_internal_token' => '',
        ]);
    }

    public function boot(): void
    {
        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
            'ensure.tenant.db.ready',
            'subscription.write.guard',
        ])->prefix('api/v1')->group(function (): void {
            Route::any('/docgen/{path?}', [DocgenBridgeController::class, 'proxy'])->where('path', '.*');
        });
    }
}
