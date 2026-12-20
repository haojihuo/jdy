<?php

declare(strict_types=1);

namespace Newcube\Nacos;

use Illuminate\Support\ServiceProvider;
use Newcube\Nacos\Console\NacosHeartbeatCommand;
use Newcube\Nacos\Console\NacosRegisterCommand;

class NacosServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nacos.php', 'nacos');

        $this->app->singleton(NacosInstanceRegistrar::class, function ($app) {
            $cfg = config('nacos');

            return NacosInstanceRegistrar::fromConfig(is_array($cfg) ? $cfg : []);
        });
    }

    public function boot(): void
    {
        $this->commands([
            NacosRegisterCommand::class,
            NacosHeartbeatCommand::class,
        ]);

        $langPath = dirname(__DIR__).DIRECTORY_SEPARATOR.'lang';
        $this->loadTranslationsFrom($langPath);
        $this->loadJsonTranslationsFrom($langPath);
    }
}
