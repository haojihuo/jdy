<?php

namespace App\Modules\Distribution\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Distribution\Services\Distribution;
use App\Modules\Distribution\Services\Signer;
use App\Support\Api;
use App\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 买家落地与归因（Q4-分销接口.md §3、§4.1）：
 *   GET  /api/v1/market/distribution/land?dist=&product_id=   记点击；有企业上下文就直接记服务端归因；总是回签名令牌 + Set-Cookie jdy2_dist（30 天）
 *   POST /api/v1/market/distribution/touch {token}             登录后把令牌（或 cookie）换成服务端归因
 * 篡改（分销码校验位不对、令牌签名不对、过期、链接停用）一律 attributed:false，不报细节。
 */
final class BuyerController extends Controller
{
    public const COOKIE = 'jdy2_dist';

    public function __construct(private readonly Distribution $dist) {}

    public function land(Request $r): JsonResponse
    {
        Distribution::assertEnabled();
        $code = strtolower(trim((string) $r->query('dist', '')));
        $link = Distribution::activeLink($code);
        $pid = (int) $r->query('product_id', 0);
        if ($link === null || ($pid > 0 && $pid !== (int) $link->product_id)) {
            return Api::ok(['attributed' => false]);
        }
        $cid = Ctx::companyId($r);
        $uid = Ctx::userId($r);
        $this->dist->click($link, $cid, $uid, (string) $r->ip().'|'.substr((string) $r->userAgent(), 0, 200));
        $now = Clock::now()->getTimestamp();
        $res = $cid > 0 ? $this->dist->attribute($link, $cid, $uid, $now, 'LOGIN') : ['attributed' => false, 'reason' => 'login_required'];
        $token = Signer::token($link->code, (int) $link->product_id, $now);
        $days = (int) config('market_distribution.attribution_days', 30);

        return Api::ok(['attributed' => $res['attributed'], 'product_id' => (int) $link->product_id, 'token' => $token,
            'expires_at' => Clock::now()->addDays($days)->toIso8601String()])
            ->cookie(self::COOKIE, $token, $days * 1440, '/', null, $r->isSecure(), true, false, 'Lax');
    }

    /** 未登录落地（网关口令即可）：记一次匿名点击，发签名令牌 + cookie；不记归因 */
    public function landPublic(Request $r): JsonResponse
    {
        Distribution::assertEnabled();
        $link = Distribution::activeLink(strtolower(trim((string) $r->query('dist', ''))));
        $pid = (int) $r->query('product_id', 0);
        if ($link === null || ($pid > 0 && $pid !== (int) $link->product_id)) {
            return Api::ok(['attributed' => false]);
        }
        $this->dist->click($link, 0, 0, (string) $r->ip().'|'.substr((string) $r->userAgent(), 0, 200));
        $now = Clock::now()->getTimestamp();
        $token = Signer::token($link->code, (int) $link->product_id, $now);
        $days = (int) config('market_distribution.attribution_days', 30);

        return Api::ok(['attributed' => false, 'reason' => 'login_required', 'product_id' => (int) $link->product_id, 'token' => $token,
            'expires_at' => Clock::now()->addDays($days)->toIso8601String()])
            ->cookie(self::COOKIE, $token, $days * 1440, '/', null, $r->isSecure(), true, false, 'Lax');
    }

    public function touch(Request $r): JsonResponse
    {
        Distribution::assertEnabled();
        $in = $r->validate(['token' => 'sometimes|nullable|string|max:200']);

        return Api::ok(self::touchToken($this->dist, (string) ($in['token'] ?? $r->cookie(self::COOKIE) ?? ''), Ctx::companyId($r), Ctx::userId($r)));
    }

    /** @return array{attributed:bool, product_id?:int} */
    public static function touchToken(Distribution $dist, string $token, int $companyId, int $userId): array
    {
        $t = $token !== '' ? Signer::parse($token, Clock::now()->getTimestamp()) : null;
        $link = $t !== null ? Distribution::activeLink($t['code']) : null;
        if ($t === null || $link === null || (int) $link->product_id !== $t['product_id'] || $companyId <= 0) {
            return ['attributed' => false];
        }
        $res = $dist->attribute($link, $companyId, $userId, $t['ts'], 'COOKIE');

        return ['attributed' => $res['attributed'], 'product_id' => (int) $link->product_id];
    }
}
