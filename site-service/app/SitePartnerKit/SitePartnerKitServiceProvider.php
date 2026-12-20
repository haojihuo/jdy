<?php

namespace App\SitePartnerKit;

use App\SitePartnerKit\Render\KitPaths;
use App\SitePartnerKit\Support\MarketClient;
use App\SitePartnerKit\Support\PartnerDirectory;
use Illuminate\Support\ServiceProvider;

/**
 * Q2 服务商素材工具（Partner Kit）。由 S1 AppServiceProvider 按 glob app/Site*\/Site*ServiceProvider.php 自动注册（S1-接口 §7）。
 *
 *   - 配置 config('site_kit')（本目录 config/site_kit.php，mergeConfigFrom，可被 config:cache 一并缓存）
 *   - 迁移 Database/migrations（表 site_kit_packages / site_kit_versions）
 *   - 渲染器挂接：把「已安装的服务商区块 / 主题」目录追加到 S1 的 site.section_paths / site.theme_paths 末尾
 *     （放最后，且键名都带 pk<id> 前缀，永远不会盖住官方区块 / 主题）
 *   - 路由在 routes/site-kit.php（S1 routes/api.php 末尾自动 require）
 */
class SitePartnerKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/site_kit.php', 'site_kit');
        $this->app->singleton(PartnerDirectory::class);
        $this->app->singleton(MarketClient::class);
        $this->app->singleton(KitService::class);
        // 在 register 里追加（S1 AppServiceProvider::boot 用 site.section_paths 注册 Blade 命名空间，要赶在它前面）
        foreach (['site.section_paths' => KitPaths::sections(), 'site.theme_paths' => KitPaths::themes()] as $key => $dir) {
            $paths = (array) config($key, []);
            if (! in_array($dir, $paths, true)) {
                $paths[] = $dir;
                config([$key => $paths]);
            }
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
    }
}
