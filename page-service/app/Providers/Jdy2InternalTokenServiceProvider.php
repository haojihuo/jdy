<?php

namespace App\Providers;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * W5（委托第二批，审计 Z-036 / Z-044 的调用方配合）：给发往平台 company / forms / datafactory 的请求统一补
 * X-Internal-Service-Token。
 *
 * 为什么用全局请求中间件、不去改 CompanyClient / FormsClient / DataFactoryClient：
 *   - 三个 client 各自拼头，逐个改容易漏（以后新加 client 也会漏）；
 *   - 写法与上游 overlay 里 print / datafactory / users / company 的做法一致（按目标地址的协议 + 主机 + 端口判断）。
 *
 * 规则：
 *   - 口令没配置（config jdy2_internal.internal_service_token 为空）→ 什么都不做；
 *   - 调用方自己已经带了这个头 → 不动；
 *   - 只发给 config page.company_url / forms_url / data_factory_url 三个地址；发往模型、ai-service、截图容器等别的地址一律不带，
 *     避免把平台口令泄露给外部。
 */
class Jdy2InternalTokenServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function boot(): void
    {
        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            try {
                $token = (string) config('jdy2_internal.internal_service_token', '');
                if ($token === '' || $request->hasHeader('X-Internal-Service-Token')) {
                    return $request;
                }
                foreach (['page.company_url', 'page.forms_url', 'page.data_factory_url'] as $key) {
                    $base = (string) config($key, '');
                    if ($base !== '' && self::sameOrigin($request, $base)) {
                        return $request->withHeader('X-Internal-Service-Token', $token);
                    }
                }
            } catch (\Throwable) {
                // 补头失败不能影响请求本身；对方的校验会兜住
            }

            return $request;
        });
    }

    /** 协议、主机、端口都相同才算同一个服务 */
    public static function sameOrigin(RequestInterface $request, string $baseUrl): bool
    {
        $parts = parse_url(trim($baseUrl));
        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http')) === 'https' ? 'https' : 'http';
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $uri = $request->getUri();
        $uriScheme = strtolower($uri->getScheme()) === 'https' ? 'https' : 'http';
        $uriPort = (int) ($uri->getPort() ?? ($uriScheme === 'https' ? 443 : 80));

        return $uriScheme === $scheme
            && strtolower($uri->getHost()) === strtolower((string) $parts['host'])
            && $uriPort === $port;
    }
}
