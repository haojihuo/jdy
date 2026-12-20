<?php

namespace App\Providers;

use App\Llm\ChatTransport;
use App\Llm\CurlTransport;
use App\Llm\ModelGateway;
use App\Page\Assistant\Shot\ContainerShooter;
use App\Page\Assistant\Shot\Shooter;
use App\Page\Platform\CompanyClient;
use App\Page\Platform\DataFactoryClient;
use App\Page\Platform\FormsClient;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 整个进程只有一个：请求里由中间件设（RequireGatewayContext），请求结束清掉
        $this->app->singleton(CompanyContext::class);

        $this->app->singleton(CompanyClient::class, fn ($app): CompanyClient => new CompanyClient(
            $app->make(CompanyContext::class),
            rtrim((string) config('page.company_url'), '/'),
            (int) config('page.platform_cache_ttl'),
            (int) config('page.http_timeout'),
        ));

        $this->app->singleton(FormsClient::class, fn ($app): FormsClient => new FormsClient(
            $app->make(CompanyContext::class),
            rtrim((string) config('page.forms_url'), '/'),
            (int) config('page.http_timeout'),
        ));

        $this->app->singleton(DataFactoryClient::class, fn ($app): DataFactoryClient => new DataFactoryClient(
            $app->make(CompanyContext::class),
            rtrim((string) config('page.data_factory_url'), '/'),
            (int) config('page.http_timeout'),
        ));

        // 页面助手：模型走流式请求、截图走容器；自动测试里换成照剧本回答的假模型、假截图
        $this->app->bind(ChatTransport::class, CurlTransport::class);
        $this->app->bind(Shooter::class, ContainerShooter::class);
        $this->app->singleton(ModelGateway::class);
    }

    public function boot(): void
    {
        // 都按「企业 + 人」限流：一个人刷不垮别的企业
        $who = fn (Request $request): string => (int) $request->attributes->get('company_id', 0).':'.(int) $request->attributes->get('user_id', 0);
        $busy = fn () => response()->json(['code' => 'PAGE_TOO_MANY', 'message' => '操作太频繁，请稍后再试'], 429);

        RateLimiter::for('page-api', fn (Request $request) => Limit::perMinute(300)->by('pg-api:'.$who($request))->response($busy));
        RateLimiter::for('page-query', fn (Request $request) => Limit::perMinute((int) config('page.query_rate_per_minute'))->by('pg-query:'.$who($request))->response($busy));
        RateLimiter::for('page-assist-poll', fn (Request $request) => Limit::perMinute(240)->by('pg-assist-poll:'.$who($request))->response($busy));
        RateLimiter::for('page-assist-send', fn (Request $request) => Limit::perMinute(20)->by('pg-assist-send:'.$who($request))->response($busy));
        RateLimiter::for('page-build', fn (Request $request) => Limit::perMinute((int) config('page.build_rate_per_minute'))->by('pg-build:'.$who($request))->response($busy));
    }
}
