<?php

namespace App\Providers;

use App\Hs\Audit;
use App\Hs\DocNumber;
use App\Hs\Gate;
use App\Hs\IdentityVerifier;
use App\Hs\Manifest;
use App\Hs\PlatformClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

/** base-kit 服务绑定（ai-locked）。业务自己的绑定放 AppServiceProvider。 */
final class HsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Manifest::class, fn () => new Manifest);
        $this->app->singleton(IdentityVerifier::class, fn () => new IdentityVerifier((string) config('hs.identity.secret'), (int) config('hs.identity.ttl')));
        $this->app->singleton(PlatformClient::class, fn () => new PlatformClient((array) config('hs.platform')));
        $this->app->singleton(Gate::class, fn ($app) => new Gate($app->make(PlatformClient::class), Cache::store(), $app->make(Manifest::class), (int) config('hs.platform.perm_cache_ttl')));
        $this->app->singleton(Audit::class, fn () => new Audit);
        $this->app->singleton(DocNumber::class, fn () => new DocNumber);
    }
}
