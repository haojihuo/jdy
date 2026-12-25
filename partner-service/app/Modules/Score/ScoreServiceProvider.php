<?php

namespace App\Modules\Score;

use App\Modules\Score\Listeners\EventIngest;
use App\Modules\Score\Services\Models;
use App\Modules\Score\Services\Relations;
use App\Modules\Score\Services\ScoreEngine;
use App\Modules\Score\Services\ScoreQuery;
use App\Modules\Score\Services\Settings;
use App\Modules\Score\Services\Tags;
use Illuminate\Support\ServiceProvider;

/**
 * E 模块注册（A 的 AppServiceProvider 自动注册）：
 *  - 有内部缓存的服务用 scoped（一次请求 / 一次队列任务内共享缓存，跨请求不串）；
 *  - 订阅全部伙伴事件（EventIngest 自己过滤），A 负责失败重派；
 *  - 平台报表 kind=score。
 */
final class ScoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([Settings::class, Models::class, Relations::class, ScoreEngine::class, Tags::class, ScoreQuery::class] as $c) {
            $this->app->scoped($c);
        }
    }

    public function boot(): void
    {
        $bus = 'App\\Modules\\Core\\Events\\PartnerEvents';
        if (class_exists($bus) && method_exists($bus, 'on')) {
            $bus::on('*', [EventIngest::class, 'handle']);
        }
        // Y（R2 P2-9 的 E 侧）：违约账单执行后撤销——平台双人单复核通过后调 billing /penalties/{no}/reverse
        $dual = 'App\\Modules\\Core\\Services\\DualReview';
        if (class_exists($dual)) {
            $dual::executor('PENALTY_REVERSE', static fn (array $p, object $req): array => app(\App\Modules\Score\Services\PenaltyBills::class)
                ->reverse((string) $p['bill_no'], (int) $req->requested_by, (int) $req->reviewer_id, (string) $req->reason));
            \App\Modules\Score\Services\PenaltyGate::register();
        }
        $admin = 'App\\Modules\\Core\\Http\\Controllers\\Admin\\PartnerAdminController';
        if (class_exists($admin) && method_exists($admin, 'report')) {
            // 用闭包：report() 的参数类型是 callable，闭包在报表类缺失时也不会在启动阶段报 TypeError
            $admin::report('score', static fn (array $range): array => \App\Modules\Score\Services\ScoreReports::score($range));
        }
    }
}
