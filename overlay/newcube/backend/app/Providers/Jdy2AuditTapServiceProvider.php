<?php

namespace App\Providers;

use App\Console\Commands\Jdy2LogFlush;
use App\Http\Middleware\Jdy2AuditTap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * jdy2 平台后台 W1（overlay 新增文件）：日志中心网关侧（A3 LG2 / LG3）。
 * bootstrap/providers.php 的一行注册由 overlay/patches.d/87-log-center.mjs 打上。
 *
 *  1. Jdy2AuditTap 放到 api 组最前面（booted 里 prepend，排在别的 Provider push 的守卫之前）：签发 X-Request-Id、请求结束后采集；
 *  2. 网关发往本机下游服务（127.0.0.1 / localhost / config atomic.*_url）的请求带上本请求的 X-Request-Id；
 *  3. 命令 jdy2:log-flush（cron 每分钟，并登记进 schedule）。
 * 配置：config/jdy2_log.php。
 */
class Jdy2AuditTapServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_log'))) {
            $this->app['config']->set('jdy2_log', []);
        }
    }

    public function boot(): void
    {
        $this->app->booted(static function (): void {
            Route::prependMiddlewareToGroup('api', Jdy2AuditTap::class);
        });

        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            try {
                $request = $request->withoutHeader(Jdy2AuditTap::HEADER);
                if (! app()->bound('request')) {
                    return $request;
                }
                $rid = app('request')->attributes->get(Jdy2AuditTap::ATTR_REQUEST_ID);
                if (! is_string($rid) || $rid === '' || ! self::isInternal((string) $request->getUri())) {
                    return $request;
                }

                return $request->withHeader(Jdy2AuditTap::HEADER, $rid);
            } catch (Throwable) {
                return $request;
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2LogFlush::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('jdy2:log-flush')->everyMinute()->withoutOverlapping(10);
            });
        }
    }

    public static function isInternal(string $uri): bool
    {
        $host = strtolower((string) parse_url($uri, PHP_URL_HOST));
        if (in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true)) {
            return true;
        }
        foreach ((array) config('atomic', []) as $key => $base) {
            if (is_string($key) && str_ends_with($key, '_url') && is_string($base) && $base !== '' && str_starts_with($uri, rtrim($base, '/').'/')) {
                return true;
            }
        }

        return false;
    }
}
