<?php

namespace App\Providers;

use App\Domain\Auth\LogSmsSender;
use App\Domain\Auth\SmsBaoSender;
use App\Domain\Auth\SmsSender;
use App\Models\PersonalAccessToken;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SmsSender::class, function () {
            return match ((string) config('sms.driver', 'log')) {
                'smsbao' => new SmsBaoSender(),
                default => new LogSmsSender(),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        $this->loadTranslationsFrom(base_path('vendor/newcube/nacos-laravel-support/lang'));
    }
}
