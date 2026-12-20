<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\PartnerClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 每日活跃打点（overlay 新增文件，合作伙伴 I 包；契约 product/13 §6.3，P2「按天登录 / 活跃」门槛条件的数据源）。
 * 由 PartnerBridgeServiceProvider 挂到 api 组。
 *
 * 规则：
 *  - 只看已登录请求（鉴权中间件写了 company_id、user_id）。身份在 $next() 之后读，那时鉴权一定跑完了，不依赖中间件顺序。
 *  - 按 (company_id, user_id, 北京日期) 每天第一次：网关缓存 Cache::add 去重（键 2 天过期），同一天后续请求零开销。
 *  - 真正的 POST /internal/partner/activity 在 terminate() 里发：Laravel 11 的 handleRequest 先 send() 响应
 *    （php-fpm 下 fastcgi_finish_request，浏览器已经拿到结果），再调 terminate —— 对用户是异步的。超时 1.5 秒。
 *  - 发失败（partner 挂了 / 没配置）：把当天的去重键删掉，下一个请求再试；PartnerClient 有 15 秒熔断，不会每个请求都等超时。
 *  - 委托会话（request attributes 里有 jdy2_delegate）不打点：那是伙伴员工在操作客户企业，不算客户企业的活跃。
 *  - 任何异常都吞掉，不影响请求本身。
 *  - K 包：同一次打点带关联识别信号 ip_hash（客户端 IP）、ua_hash（User-Agent），都是 SHA-256(盐|kind|原文) 的十六进制，
 *    盐 = PARTNER_SIGNAL_SALT（jdy2.conf 的 JDY2_PARTNER_SIGNAL_SALT）；盐为空不带哈希。partner-service 转给评分模块做关联企业识别。
 */
class Jdy2ActivityPing
{
    private const ATTR = 'jdy2_activity_ping';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $this->mark($request);
        } catch (Throwable) {
            // 打点永远不影响请求
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $p = $request->attributes->get(self::ATTR);
        if (! is_array($p)) {
            return;
        }
        $request->attributes->remove(self::ATTR);
        try {
            $ok = PartnerClient::activity((int) $p['company_id'], (int) $p['user_id'], (string) $p['date'], (string) $p['at'], (array) ($p['signals'] ?? []));
            if (! $ok) {
                Cache::forget((string) $p['key']);
            }
        } catch (Throwable $e) {
            try {
                Cache::forget((string) $p['key']);
            } catch (Throwable) {
            }
            Log::debug('jdy2_partner.activity_failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    private function mark(Request $request): void
    {
        if (! (bool) config('atomic.partner_activity_ping', true) || ! PartnerClient::configured()) {
            return;
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0 || $request->attributes->has('jdy2_delegate')) {
            return;
        }
        $now = now('Asia/Shanghai');
        $date = $now->format('Y-m-d');
        $key = 'jdy2:partner:act:'.$companyId.':'.$userId.':'.$now->format('Ymd');
        if (! Cache::add($key, 1, 172800)) {
            return;
        }
        $request->attributes->set(self::ATTR, [
            'key' => $key,
            'company_id' => $companyId,
            'user_id' => $userId,
            'date' => $date,
            'at' => $now->toIso8601String(),
            'signals' => self::signals($request),
        ]);
    }

    /** @return array{ip_hash?: string, ua_hash?: string} */
    public static function signals(Request $request): array
    {
        $salt = (string) config('atomic.partner_signal_salt', '');
        if ($salt === '') {
            return [];
        }
        $out = [];
        $ip = trim((string) $request->ip());
        if ($ip !== '') {
            $out['ip_hash'] = hash('sha256', $salt.'|IP|'.$ip);
        }
        $ua = trim((string) $request->userAgent());
        if ($ua !== '') {
            $out['ua_hash'] = hash('sha256', $salt.'|DEVICE|'.mb_substr($ua, 0, 512));
        }

        return $out;
    }
}
