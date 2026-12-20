<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2FileGuard;
use App\Http\Middleware\Jdy2FileLinkFilter;
use App\Http\Middleware\Jdy2OssGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/**
 * 附件权限与短期地址（S06-1 / S06-4 / S06-10 / S06-13，overlay 新增文件；由 patches.d/99z-xd-file-access.mjs 注册）。
 * 开关见 config/jdy2_files.php；说明见 product/fix-handoff/XD-附件.md。
 */
class Jdy2FileAccessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_files'))) {
            $this->app['config']->set('jdy2_files', []);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            /** @var Router $router */
            $router = $this->app->make(Router::class);
            Route::pushMiddlewareToGroup('api', Jdy2FileGuard::class);
            if (! in_array(Jdy2FileGuard::class, $router->middlewarePriority, true)) {
                $at = array_search(Jdy2OssGuard::class, $router->middlewarePriority, true);
                $at === false ? $router->middlewarePriority[] = Jdy2FileGuard::class
                    : array_splice($router->middlewarePriority, $at + 1, 0, [Jdy2FileGuard::class]);
            }
            // 别的包也往最前面放；等大家都放完再放，才是最外层
            Route::prependMiddlewareToGroup('api', Jdy2FileLinkFilter::class);
        });

        // 文件服务的校验错误在没有 Accept 时会变成跳转，跟随后就是「200 但什么都没存」（S06-13）
        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            $oss = rtrim((string) config('atomic.oss_url'), '/');

            return $oss !== '' && ! $request->hasHeader('Accept') && str_starts_with((string) $request->getUri(), $oss.'/')
                ? $request->withHeader('Accept', 'application/json') : $request;
        });
    }
}
