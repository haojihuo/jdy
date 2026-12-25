<?php

declare(strict_types=1);

namespace Jdy2\Release;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** 给各服务挂 release-holds 这一个只读接口。各服务自己的 Provider 只写用哪个类。 */
abstract class HoldsServiceProvider extends ServiceProvider
{
    /** @return class-string<HoldsEndpoint> */
    abstract protected function endpoint(): string;

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/release_holds.php', 'release_holds');
    }

    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::get('api/v1/internal/release-holds/{cid}', $this->endpoint())->where('cid', '[1-9][0-9]{0,17}');
        }
    }
}
