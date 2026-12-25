<?php

namespace App\SiteTemplate;

use App\SiteTemplate\Console\TemplateCovers;
use App\SiteTemplate\Console\TemplateDump;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/** 官网模板（契约 product/74）。由 AppServiceProvider 按 app/Site*\/Site*ServiceProvider.php 自动注册。 */
class SiteTemplateServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SampleContentGuard::class], 'site.publish_guards');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        // 按企业限次：真实预览要现场渲染。企业号来自网关核验过的请求头，和 site-api 一样
        $by = static fn (Request $r): string => 'c:'.$r->header('X-Company-Id', '').':'.$r->ip();
        RateLimiter::for('site-template-preview', static fn (Request $r) => Limit::perMinute(30)->by('tpl-p:'.$by($r)));
        RateLimiter::for('site-template-write', static fn (Request $r) => Limit::perMinute(10)->by('tpl-w:'.$by($r)));
        if ($this->app->runningInConsole()) {
            $this->commands([TemplateDump::class, TemplateCovers::class]);
        }
    }
}
