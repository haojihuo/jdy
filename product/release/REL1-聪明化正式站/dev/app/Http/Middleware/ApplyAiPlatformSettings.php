<?php

namespace App\Http\Middleware;

use App\Domain\PlatformSettings\AiPlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台后台 Y4（契约 24；A4 C7）：每个请求开头把平台库里的 AI 额度 / 限流 / SSE 设置覆盖到 config（缓存 30 秒）。
 * 读不到库一律不覆盖（= 用 env），不拦请求。队列任务由 AppServiceProvider 的 Queue::before 做同样的事。
 */
class ApplyAiPlatformSettings
{
    public function handle(Request $request, Closure $next): Response
    {
        AiPlatformSettings::apply();

        return $next($request);
    }
}
