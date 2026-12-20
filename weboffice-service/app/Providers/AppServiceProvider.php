<?php

namespace App\Providers;

use App\WebOffice\DocxFooterGuard;
use App\WebOffice\FetchUrlGuard;
use App\WebOffice\LinkSigner;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 直链签名密钥：从 APP_KEY 派生，不另外配
        $this->app->singleton(LinkSigner::class, function (): LinkSigner {
            $key = (string) config('app.key');
            if (str_starts_with($key, 'base64:')) {
                $key = (string) base64_decode(substr($key, 7), true);
            }

            return new LinkSigner(hash('sha256', 'weboffice-link:'.$key, true));
        });

        $this->app->bind(DocxFooterGuard::class, fn (): DocxFooterGuard => new DocxFooterGuard((int) config('weboffice.max_unzip_mb')));

        // 按地址登记时的地址校验（Z-055）。测试里换掉这个绑定以注入假的 DNS 解析
        $this->app->bind(FetchUrlGuard::class, fn (): FetchUrlGuard => new FetchUrlGuard(
            (string) config('weboffice.gateway_url'),
            (array) config('weboffice.fetch_allow_hosts'),
        ));
    }

    public function boot(): void
    {
        // 业务接口限流（Z-162）：所有请求都来自网关同一个地址，按 IP 限没有意义，按「企业 + 用户」限。
        // 读接口宽一些；登记文档和签 token 每次都会落盘 / 插行，单独收紧，免得被用来灌表占磁盘。
        $key = static fn (Request $request): string => $request->headers->get('X-Company-Id', '0').':'.$request->headers->get('X-User-Id', '0').':'.$request->ip();
        RateLimiter::for('weboffice-read', fn (Request $request) => Limit::perMinute(max(1, (int) config('weboffice.rate_read_per_minute')))->by('r:'.$key($request)));
        RateLimiter::for('weboffice-write', fn (Request $request) => Limit::perMinute(max(1, (int) config('weboffice.rate_write_per_minute')))->by('w:'.$key($request)));
    }
}
