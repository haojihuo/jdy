<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 官网上架与分销 Q5：未登录买家的分销落地口（overlay 新增文件；契约 product/29 J6，接口 product/site-handoff/Q4-分销接口.md 变更记录 4）。
 *
 *   GET /api/v1/market-public/distribution/land?dist=<16 位码>&product_id=<id>
 *     → market GET /api/v1/market/public/distribution/land（带 X-Market-Gateway-Token，不带任何企业 / 用户头）
 *
 * 为什么另开 market-public 前缀：/api/v1/market/{path} 的通配转发要求登录（users.service.token.auth），
 * 免登录口单独挂，不动 MarketBridge。只认 GET、只认这一条路径；参数先按格式过滤（码格式不对直接 {attributed:false}，不打 market）；
 * 回包原样转发；market 的 Set-Cookie 只放行 jdy2_dist（HttpOnly、SameSite=Lax），其余 cookie 丢弃。
 * 登录后由前端调现有 POST /api/v1/market/distribution/touch {token}（走 MarketBridge，带企业上下文）换成服务端归因。
 * 限流：每 IP 每分钟 60 次（Jdy2SiteMarketMenuServiceProvider 注册路由时挂 throttle）。
 */
class Jdy2DistributionLandController
{
    private const UPSTREAM = '/api/v1/market/public/distribution/land';

    public const COOKIE = 'jdy2_dist';

    public function land(Request $request): Response
    {
        $dist = (string) $request->query('dist', '');
        $pid = (string) $request->query('product_id', '');
        if (preg_match('/^[a-z0-9]{16}$/', $dist) !== 1 || preg_match('/^[1-9][0-9]{0,17}$/', $pid) !== 1) {
            return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['attributed' => false]]);
        }
        $base = rtrim((string) config('jdy2_market.url', ''), '/');
        $token = (string) config('jdy2_market.gateway_token', '');
        if ($base === '' || $token === '') {
            return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '应用市场服务暂时不可用，请稍后再试。', 'data' => null], 503);
        }
        try {
            $resp = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Market-Gateway-Token' => $token,
                'X-Forwarded-For' => (string) $request->ip(),
                'User-Agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ])->connectTimeout(3)->timeout(8)->get($base.self::UPSTREAM, ['dist' => $dist, 'product_id' => $pid]);
        } catch (Throwable $e) {
            Log::warning('jdy2_dist.land_failed', ['error' => class_basename($e)]);

            return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '应用市场服务暂时不可用，请稍后再试。', 'data' => null], 503);
        }
        $body = $resp->json();
        if (! is_array($body)) {
            return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '应用市场服务暂时不可用，请稍后再试。', 'data' => null], 503);
        }
        $out = response()->json($body, $resp->status() >= 500 ? 503 : $resp->status());
        foreach ((array) $resp->toPsrResponse()->getHeader('Set-Cookie') as $line) {
            $c = self::distCookie((string) $line);
            if ($c !== null) {
                $out->headers->setCookie($c);
            }
        }

        return $out;
    }

    /** 只放行 jdy2_dist：值只允许令牌字符，属性由网关重设（不信 market 给的 Domain / Path） */
    public static function distCookie(string $line): ?Cookie
    {
        if (preg_match('/^\s*'.self::COOKIE.'=([A-Za-z0-9._-]{1,400})\s*(;|$)/', $line, $m) !== 1) {
            return null;
        }
        $maxAge = 30 * 86400;
        if (preg_match('/;\s*max-age=(\d{1,8})/i', $line, $mm) === 1) {
            $maxAge = min($maxAge, (int) $mm[1]);
        }

        return Cookie::create(self::COOKIE, $m[1], time() + $maxAge, '/', null, null, true, false, Cookie::SAMESITE_LAX);
    }
}
