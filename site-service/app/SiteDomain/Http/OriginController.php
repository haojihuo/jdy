<?php

namespace App\SiteDomain\Http;

use App\Http\Controllers\PublicController;
use App\Site\Models\Site;
use App\Site\Support\SiteException;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\OriginManifest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * 官网机转来的留言 / 统计（官网机约定.md §4）。验签后把访客 IP 换成签名里的那个，再走现有公开接口的同一套逻辑。
 */
class OriginController
{
    public function leads(Request $r): Response
    {
        $site = $this->verify($r, 'leads', 30);

        return app()->call([app(PublicController::class), 'lead'], ['request' => $r, 'key' => $site->public_key]);
    }

    public function visit(Request $r): Response
    {
        $site = $this->verify($r, 'visit', (int) config('site.visit_rate', 60));

        return app()->call([app(PublicController::class), 'visit'], ['request' => $r, 'key' => $site->public_key]);
    }

    private function verify(Request $r, string $what, int $perMinute): Site
    {
        $h = static fn (string $k): string => (string) $r->headers->get('X-Site-Origin-'.$k, '');
        $from = 'sitedom:sigfail:'.$r->ip();
        if (RateLimiter::tooManyAttempts($from, 120)) {
            throw new SiteException(429, 'TOO_MANY_REQUESTS', '请求太频繁');
        }
        $deny = static function (string $why) use ($from, $what): never {
            // 域名刚解绑 / 重放不算伪造：所有转发都来自官网机一个地址，算进去会连累别的客户
            in_array($why, ['domain', 'replay'], true) || RateLimiter::hit($from, 60);
            Log::warning('site.origin.sign_invalid', ['what' => $what, 'why' => $why]);   // 不记头的内容
            throw new SiteException(403, 'ORIGIN_SIGN_INVALID', '请求无效');
        };
        $id = $h('Site');
        $host = $h('Host');
        $ip = $h('Ip');
        $ts = $h('Ts');
        $nonce = $h('Nonce');
        if ($h('Version') !== '1' || preg_match('/^[1-9]\d{0,17}$/D', $id) !== 1 || preg_match('/^[a-z0-9.-]{4,253}$/D', $host) !== 1 || filter_var($ip, FILTER_VALIDATE_IP) === false
            || preg_match('/^\d{10}$/D', $ts) !== 1 || preg_match('/^[a-f0-9]{32}$/D', $nonce) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $h('Sign')) !== 1) {
            $deny('format');
        }
        if (strlen($r->getContent()) > 65536) {
            throw new SiteException(413, 'TOO_LARGE', '内容太大');
        }
        if (abs(now()->timestamp - (int) $ts) > (int) config('site_domain.forward_skew', 300)) {
            $deny('time');
        }
        $site = Site::query()->find((int) $id);
        $key = $site !== null ? OriginManifest::forwardKey($site) : str_repeat('0', 64);
        if (! hash_equals(self::sign($key, '/site-api/v1/origin/'.$what, $id, $host, $ip, $ts, $nonce, $r->getContent()), $h('Sign')) || $site === null) {
            $deny('sign');
        }
        if (! SiteDomain::query()->where(['site_id' => $site->id, 'domain' => $host])->whereIn('status', ['cert_issuing', 'active'])->exists()) {
            $deny('domain');
        }
        // 签名对了才占 nonce，免得被人用乱填的请求占满
        if (! Cache::add('sitedom:nonce:'.$site->id.':'.$nonce, 1, 660)) {
            $deny('replay');
        }
        $k = 'sitedom:fwd:'.$what.':'.$ip;
        if (! RateLimiter::attempt($k, max(1, $perMinute), static fn (): bool => true, 60)) {
            throw new SiteException(429, 'TOO_MANY_REQUESTS', '提交太频繁，请稍后再试');
        }
        // 下游用 $request->ip() 做限流、去重、独立访客：换成签名过的访客 IP
        foreach (['X-Forwarded-For', 'X-Real-IP', 'Forwarded', 'Cookie', 'Authorization'] as $x) {
            $r->headers->remove($x);
        }
        $r->server->set('REMOTE_ADDR', $ip);

        return $site;
    }

    public static function sign(string $key, string $path, string $site, string $host, string $ip, string $ts, string $nonce, string $body): string
    {
        return hash_hmac('sha256', implode("\n", ['v1', 'POST', $path, $site, $host, $ip, $ts, $nonce, hash('sha256', $body)]), $key);
    }
}
