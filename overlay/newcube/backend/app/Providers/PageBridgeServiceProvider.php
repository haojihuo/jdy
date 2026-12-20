<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\PageBridgeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 自定义页面微服务（page-service，127.0.0.1:9224）接入网关（overlay 新增文件）。
 * 由 AiBridgeServiceProvider::register() 顺带 $this->app->register()，providers.php 不加新锚点。
 *
 *   /api/v1/pages/*  → page-service /api/v1/pages/*
 *
 * 只有登录用户能到：走网关既有的鉴权中间件（和问卷、AI、单据生成的转发同一组），企业号、用户号由网关按登录状态盖上。
 * 没有公开入口。
 *
 * 配置来自 .env，经 config/jdy2_bridge.php 读入（不改上游 config/*.php）：
 *   ATOMIC_PAGE_URL=http://127.0.0.1:9224
 *   PAGE_INTERNAL_TOKEN=<和 page-service 的 .env 同值；为空时转发一律 503>
 */
class PageBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 值来自 config/jdy2_bridge.php（那里读 .env）；这里只并进 config('atomic.*')，config:cache 之后照样生效
        \App\Support\Jdy2\BridgeConfig::mergeIntoAtomic($this->app, [
            'page_url' => 'http://127.0.0.1:9224',
            'page_internal_token' => '',
        ]);
    }

    public function boot(): void
    {
        // 页面取数是用 POST 发的读操作（参数放在请求体里），不过「套餐到期只读」那道写守卫：到期的企业照样能看页面
        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
            'ensure.tenant.db.ready',
        ])->prefix('api/v1')->group(function (): void {
            Route::post('/pages/{id}/query', [PageBridgeController::class, 'query'])->whereNumber('id');
        });

        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
            'ensure.tenant.db.ready',
            'subscription.write.guard',
        ])->prefix('api/v1')->group(function (): void {
            Route::any('/pages/{path?}', [PageBridgeController::class, 'proxy'])->where('path', '.*');
        });
    }
}
