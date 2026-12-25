<?php

namespace App\SiteLibrary;

use App\SiteLibrary\Console\LibraryImport;
use App\SiteLibrary\Console\LibraryList;
use App\SiteLibrary\Console\LibraryPurge;
use App\SiteLibrary\Console\LibraryRestore;
use App\SiteLibrary\Console\LibraryRetire;
use App\SiteLibrary\Console\LibrarySizes;
use Illuminate\Support\ServiceProvider;

/**
 * 平台素材库（契约 product/50）。S1 的 AppServiceProvider 按 app/Site*\/Site*ServiceProvider.php 自动注册本类；
 * 路由 routes/site-library.php 由 routes/api.php 自动 require。
 */
class SiteLibraryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'site_library');
        $this->app->scoped(LibraryCatalog::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        if ($this->app->runningInConsole()) {
            $this->commands([LibraryImport::class, LibraryRetire::class, LibraryRestore::class, LibraryList::class, LibraryPurge::class, LibrarySizes::class]);
        }
    }
}
