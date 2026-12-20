<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 官网素材公开截图（overlay 新增文件；FD8 修复 F3，E07 P1-4 / E08 P2-11）。
 *
 *   GET /api/v1/market/public/site-items/{code}/shots/{n}
 *     → market GET /api/v1/market/public/site-items/{code}/shots/{n}（带 X-Market-Gateway-Token，不带任何企业 / 用户头）
 *
 * market 侧这条路由本来就是「免登录、只出在售商品当前版本清单内的图片」（SiteItems/routes.php、SiteCatalog），
 * 商品 icon / media / 浏览列表 cover 都存的是这个地址；但网关的 /api/v1/market/{path} 通配要求登录，浏览器 <img> 不带 token → 401 裂图。
 * 这里只把这一条形状的 GET 放成免登录：路径参数先按格式过滤；回包只放行图片类型（png / jpeg / webp / gif），其余一律 404；
 * 不转任何 cookie；带 nosniff + CSP sandbox。私密文件（伙伴资质、附件等）不走这里。
 * 由 MarketBridgeServiceProvider 注册在 /market/{path} 通配之前（同一 Provider 内注册顺序 = 匹配顺序），限流每 IP 每分钟 240 次。
 */
class Jdy2MarketPublicShotController
{
    public const CODE_PATTERN = '[A-Za-z0-9._-]{1,120}';

    private const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    public function shot(Request $request, string $code, string $n): Response
    {
        if (preg_match('/^'.self::CODE_PATTERN.'$/', $code) !== 1 || str_contains($code, '..') || preg_match('/^\d{1,3}$/', $n) !== 1) {
            return $this->notFound();
        }
        $base = rtrim((string) config('jdy2_market.url', ''), '/');
        $token = (string) config('jdy2_market.gateway_token', '');
        if ($base === '' || $token === '') {
            return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '应用市场服务暂时不可用，请稍后再试。', 'data' => null], 503);
        }
        try {
            $resp = Http::withHeaders([
                'Accept' => 'image/*',
                'X-Market-Gateway-Token' => $token,
                'X-Forwarded-For' => (string) $request->ip(),
            ])->connectTimeout(3)->timeout(10)->get($base.'/api/v1/market/public/site-items/'.rawurlencode($code).'/shots/'.((int) $n));
        } catch (Throwable $e) {
            Log::warning('jdy2_market.public_shot_failed', ['error' => class_basename($e)]);

            return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '应用市场服务暂时不可用，请稍后再试。', 'data' => null], 503);
        }
        $type = strtolower(trim(explode(';', (string) $resp->header('Content-Type'))[0]));
        if ($resp->status() !== 200 || ! in_array($type, self::IMAGE_TYPES, true)) {
            return $this->notFound();
        }

        return response($resp->body(), 200, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Content-Disposition' => 'inline',
            // 公开的商品展示图：允许共享缓存短时间缓存（下架后最多 10 分钟内仍可能看到旧图）
            'Cache-Control' => 'public, max-age=600',
        ]);
    }

    private function notFound(): Response
    {
        return response()->json(['code' => 'NOT_FOUND', 'message' => '截图不存在', 'data' => null], 404);
    }
}
