<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\Jdy2DistributionLandController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * 官网上架与分销 Q5：把未登录落地时网关种下的 HttpOnly cookie `jdy2_dist` 带给 market（overlay 新增文件）。
 *
 * MarketBridge 只转发原始请求体、不转 cookie。这里只对下面几条 JSON POST 生效：
 *   POST api/v1/market/distribution/touch                 body 没有 token     → 补 token
 *   POST api/v1/market/orders | cart/checkout |
 *        purchase-requests/{id}/checkout                  body 没有 dist_token → 补 dist_token
 * 令牌只认签名令牌字符集，校验与归因都在 market（Signer 验签、30 天、停用链接）；前端自己带了就不动。
 * multipart / 非 JSON 体一律不动。挂 api 组（Jdy2SiteMarketMenuServiceProvider）。
 */
class Jdy2DistCookieRelay
{
    private const TOUCH = 'api/v1/market/distribution/touch';

    private const ORDER_PATHS = '#^api/v1/market/(orders|cart/checkout|purchase-requests/\d+/checkout)$#';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST')) {
            $path = trim($request->path(), '/');
            $field = $path === self::TOUCH ? 'token' : (preg_match(self::ORDER_PATHS, $path) === 1 ? 'dist_token' : null);
            if ($field !== null) {
                $this->relay($request, $field);
            }
        }

        return $next($request);
    }

    private function relay(Request $request, string $field): void
    {
        $token = (string) $request->cookies->get(Jdy2DistributionLandController::COOKIE, '');
        if (preg_match('/^[A-Za-z0-9._-]{1,200}$/', $token) !== 1) {
            return;
        }
        $type = (string) $request->headers->get('Content-Type', '');
        $raw = (string) $request->getContent();
        if ($raw !== '' && stripos($type, 'json') === false) {
            return;
        }
        $body = $raw === '' ? [] : json_decode($raw, true);
        if (! is_array($body) || array_is_list($body) && $body !== []) {
            return;
        }
        if (isset($body[$field]) && is_string($body[$field]) && $body[$field] !== '') {
            return;
        }
        $body[$field] = $token;
        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $request->initialize($request->query->all(), $request->request->all(), $request->attributes->all(),
            $request->cookies->all(), $request->files->all(), $request->server->all(), $json);
        $request->headers->set('Content-Type', 'application/json');
        $request->setJson(new InputBag($body));
    }
}
