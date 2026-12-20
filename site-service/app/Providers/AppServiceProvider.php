<?php

namespace App\Providers;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Content\ContentReader;
use App\Site\Content\PlatformClient;
use App\Site\Publish\PublishFs;
use App\Site\Render\AssetBundle;
use App\Site\Render\Renderer;
use App\Support\Billing\BillingClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * S1：单例注册、Blade 命名空间（S2 模板用 sections:: / themes:: / site-pages::）、限流器，
 * 以及模块自动注册（S1-接口 §7：app/Site*\/Site*ServiceProvider.php，不用改 bootstrap/providers.php）。
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([SectionRegistry::class, ThemeRegistry::class, PlatformClient::class, ContentReader::class, ConfigValidator::class,
            Renderer::class, AssetBundle::class, PublishFs::class, BillingClient::class] as $c) {
            $this->app->singleton($c);
        }
        foreach (glob(app_path('Site*/Site*ServiceProvider.php')) ?: [] as $file) {
            $module = basename(dirname($file));
            $class = 'App\\'.$module.'\\'.basename($file, '.php');
            if ($module === 'Site' || preg_match('/^Site[A-Za-z0-9]+$/', $module) !== 1) {
                continue;
            }
            if (class_exists($class)) {
                $this->app->register($class);
            }
        }
    }

    public function boot(): void
    {
        View::addNamespace('sections', array_values(array_filter((array) config('site.section_paths', []), 'is_string')));
        View::addNamespace('themes', array_values(array_filter((array) config('site.theme_paths', []), 'is_string')));
        View::addNamespace('site-pages', resource_path('views/site-pages'));

        $ip = fn (Request $r): string => (string) $r->ip();
        RateLimiter::for('site-api', fn (Request $r) => Limit::perMinute(240)->by('u:'.$r->header('X-Company-Id', '').':'.$r->header('X-User-Id', '').':'.$ip($r)));
        // 按「企业 + 人」：站点服务单独一台时，来源地址都是应用机，按地址会变成全平台共用
        RateLimiter::for('site-market-refresh', fn (Request $r) => Limit::perMinute(10)->by('mr:'.$r->header('X-Company-Id', '').':'.$r->header('X-User-Id', '')));
        RateLimiter::for('site-preview', fn (Request $r) => Limit::perMinute(240)->by($ip($r)));
        RateLimiter::for('site-visit', fn (Request $r) => Limit::perMinute((int) config('site.visit_rate', 60))->by($ip($r)));
        RateLimiter::for('site-items', fn (Request $r) => Limit::perMinute((int) config('site.items_rate', 60))->by($ip($r)));
        RateLimiter::for('site-lead', fn (Request $r) => Limit::perMinute(30)->by($ip($r)));   // 粗闸；精细限流在 LeadService
        RateLimiter::for('site-fallback', fn (Request $r) => Limit::perMinute(600)->by($ip($r)));
    }
}
