<?php

namespace App\Providers;

use App\Infrastructure\Mongo\TenantMongoStore;
use App\Infrastructure\Mongo\TenantMongoWriter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(TenantMongoStore::class, TenantMongoWriter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
