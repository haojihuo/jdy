<?php

namespace App\Market\Http;

use App\Market\MarketConfig;
use App\Market\Resp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ai-service 市场内部口（installer 调）的口令与身份校验（MG 共同约定）。
 *
 *   - 带反代头（X-Forwarded-For / X-Real-IP / Forwarded / X-Forwarded-Host）→ 404：这些口只给本机 installer，
 *     网关不转发；从反代进来说明被人对外暴露了，装作不存在；
 *   - 服务端没配 AI_MARKET_TOKEN → 403 MARKET_TOKEN_NOT_CONFIGURED（漏配不能变成放行）；
 *   - 口令缺失或不对 → 403 FORBIDDEN（hash_equals 常量时间比较）；
 *   - 缺 X-Company-Id 或不是正整数 → 422 VALIDATION_FAILED。企业只认这个可信头，请求体 / 查询串里的 company_id 一律不看。
 *
 * 校验通过后把企业 / 操作人放进 request attributes：market_company_id、market_user_id。
 */
class MarketInternalAuth
{
    private const PROXY_HEADERS = ['X-Forwarded-For', 'X-Real-IP', 'Forwarded', 'X-Forwarded-Host'];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::PROXY_HEADERS as $h) {
            if ($request->headers->has($h)) {
                return Resp::error('NOT_FOUND', 'Not Found', 404);
            }
        }

        $expected = MarketConfig::inboundToken();
        if ($expected === '') {
            return Resp::error('MARKET_TOKEN_NOT_CONFIGURED', '市场内部口令未配置', 403);
        }
        $given = (string) $request->headers->get('X-Market-Internal-Token', '');
        if ($given === '' || ! hash_equals($expected, $given)) {
            return Resp::error('FORBIDDEN', '口令无效', 403);
        }

        $cid = trim((string) $request->headers->get('X-Company-Id', ''));
        if ($cid === '' || ! ctype_digit($cid) || (int) $cid <= 0) {
            return Resp::error('VALIDATION_FAILED', '缺少企业', 422, ['errors' => ['X-Company-Id' => ['必须是正整数']]]);
        }
        $uid = trim((string) $request->headers->get('X-User-Id', '0'));

        $request->attributes->set('market_company_id', (int) $cid);
        $request->attributes->set('market_user_id', ctype_digit($uid) ? (int) $uid : 0);

        return $next($request);
    }
}
