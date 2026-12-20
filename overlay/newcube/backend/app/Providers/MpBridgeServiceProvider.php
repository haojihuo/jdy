<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\MpBridgeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 微信小程序能力桥（overlay 新增文件）：小程序码 / 订阅消息 / openid 绑定。
 * 由 AiBridgeServiceProvider::register() 顺带 $this->app->register()，providers.php 不加新锚点。
 *
 *   GET  /api/v1/mp/config      小程序侧启动时拉：是否已配置 AppSecret、可用的订阅消息模板 id（按用途 key）
 *   POST /api/v1/mp/session     { code } → jscode2session，把 openid 绑到当前登录用户（只回 { bound: true }，不回 openid）
 *   GET  /api/v1/mp/wxacode     ?page=pages/survey/fill&scene=s=CODE&width=430 → getwxacodeunlimit，直接回 image/png
 *   POST /api/v1/mp/subscribe   { template_ids: [] } 记录用户在 requestSubscribeMessage 里点了「允许」的模板（一次性授权）
 *   POST /api/v1/mp/notify      内部接口（X-Internal-Token = AI_INTERNAL_TOKEN）：{ company_id, user_id, template_key, data, page }
 *                               → subscribeMessage.send；没绑 openid / 没授权 → 200 { sent: false, reason }
 *
 * AppSecret 绝不入库、不进代码：全部来自网关 .env（由 /opt/jdy2/jdy2.conf 的 JDY2_MP_* 经 06-gateway-env 写入）。
 * 没配 MP_APPSECRET 时所有需要微信接口的路由回 503 MP_NOT_CONFIGURED，小程序端据此静默降级。
 *
 *   MP_APPID=wx...
 *   MP_APPSECRET=...
 *   MP_ENV_VERSION=release|trial|develop         小程序码指向的版本（默认 release；审核前用 trial）
 *   MP_SUBSCRIBE_TEMPLATES={"survey_result":"tmpl...","message":"tmpl..."}   用途 key → 模板 id（JSON）
 */
class MpBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 值来自 config/jdy2_bridge.php（那里读 .env）；这里只并进 config('atomic.*')，config:cache 之后照样生效
        \App\Support\Jdy2\BridgeConfig::mergeIntoAtomic($this->app, [
            'mp_appid' => '',
            'mp_appsecret' => '',
            'mp_env_version' => 'release',
            'mp_subscribe_templates' => [],
        ]);
    }

    public function boot(): void
    {
        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
        ])->prefix('api/v1/mp')->group(function (): void {
            Route::get('/config', [MpBridgeController::class, 'config']);
            Route::post('/session', [MpBridgeController::class, 'session']);
            Route::get('/wxacode', [MpBridgeController::class, 'wxacode']); // 限流在控制器里按「企业 + 人」算
            Route::post('/subscribe', [MpBridgeController::class, 'subscribe']);
        });

        // 内部推送：只认 X-Internal-Token（与 ai-service / crontab 共享的 AI_INTERNAL_TOKEN），不走用户鉴权
        Route::middleware(['api', 'throttle:600,1,jdy2-mp-notify:'])->prefix('api/v1/mp')->group(function (): void {
            Route::post('/notify', [MpBridgeController::class, 'notify']);
        });
    }
}
