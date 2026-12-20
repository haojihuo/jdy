<?php

namespace App\Providers;

use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Platform\WorkflowClient;
use App\Docgen\Rules\LockSync;
use App\Docgen\Tenancy\CompanyContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 整个进程只有一个：请求里由中间件设，worker 里每个任务设
        $this->app->singleton(CompanyContext::class);

        $this->app->singleton(CompanyClient::class, fn ($app): CompanyClient => new CompanyClient(
            $app->make(CompanyContext::class),
            rtrim((string) config('docgen.company_url'), '/'),
            (int) config('docgen.platform_cache_ttl'),
            (int) config('docgen.http_timeout'),
            $app->make(FormsClient::class),
        ));

        $this->app->singleton(FormsClient::class, fn ($app): FormsClient => new FormsClient(
            $app->make(CompanyContext::class),
            rtrim((string) config('docgen.forms_url'), '/'),
            (string) config('docgen.internal_token'),
            (int) config('docgen.http_timeout'),
        ));

        $this->app->singleton(WorkflowClient::class, fn ($app): WorkflowClient => new WorkflowClient(
            $app->make(CompanyContext::class),
            rtrim((string) config('docgen.workflow_url'), '/'),
            (string) config('docgen.internal_token'),
            (int) config('docgen.http_timeout'),
        ));

        $this->app->singleton(LockSync::class, fn ($app): LockSync => new LockSync(
            $app->make(CompanyContext::class),
            rtrim((string) config('docgen.company_url'), '/'),
            (string) config('docgen.internal_token'),
            (int) config('docgen.http_timeout'),
            (int) config('docgen.lock_reconcile_seconds'),
        ));
    }

    public function boot(): void
    {
        // 预览、开始生成：按「企业 + 人」限流，一个人刷不垮别的企业
        RateLimiter::for('docgen-trigger', function (Request $request) {
            $key = (int) $request->attributes->get('company_id', 0).':'.(int) $request->attributes->get('user_id', 0);

            return Limit::perMinute((int) config('docgen.trigger_rate_per_minute'))->by('dg-trigger:'.$key)
                ->response(fn () => response()->json(['code' => 'DOCGEN_TOO_MANY', 'message' => '操作太频繁，请稍后再试'], 429));
        });
        RateLimiter::for('docgen-api', function (Request $request) {
            $key = (int) $request->attributes->get('company_id', 0).':'.(int) $request->attributes->get('user_id', 0);

            return Limit::perMinute(300)->by('dg-api:'.$key);
        });
    }
}
