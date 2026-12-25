<?php

namespace App\Http\Controllers;

use App\Deploy\DeployService;
use App\Gateway\IdentitySigner;
use App\Gateway\SessionService;
use App\Models\HsAudit;
use App\Models\HsSystem;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * 写死系统网关的「对外」半边（方案 §4.2），和 nginx 配合：
 *
 *   5174 前端站点
 *     location ~ ^/hs/(?<slug>…)/_hs/   → 直接到控制面（enter / logout，不需要会话）
 *     location ~ ^/hs/(?<slug>…)/       → auth_request /_hs/auth → 200 则 proxy_pass 到 X-HS-Upstream，并带上签过名的身份头
 *
 * 控制面在 auth 里做：找系统 → 校会话 cookie → 路径黑名单 → 签身份头（含 method + uri）→ 回上游地址。
 * 浏览器里只有一个 HttpOnly、Path=/hs/{slug}、SameSite=Strict 的短期 cookie。
 */
class GatewayController extends Controller
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly IdentitySigner $signer,
        private readonly DeployService $deploy,
    ) {}

    /** nginx auth_request 子请求 */
    public function auth(Request $request): BaseResponse
    {
        $uri = (string) $request->header('X-Original-URI', '');
        $method = strtoupper((string) $request->header('X-Original-Method', $request->method()));
        $slug = $this->slugFromUri($uri);
        if ($slug === null) {
            return $this->deny(404, 'bad path');
        }
        // 判断归属、签名、转发必须是同一个地址：nginx 会把 .%2e 这类写法还原后再挑静态目录，这里却按原文认系统，
        // 甲系统的人就能看到乙系统的原型（2026-12-24）。还原后会变样、或指向别的系统的，一律不收；收下的原样签名、原样转发。
        $path = $this->plainPath($uri);
        $picked = $request->header('X-HS-Slug');   // nginx 实际挑中的系统（它自己填，外面带来的会被盖掉）
        if ($path === null || $this->slugFromUri($path) !== $slug || ($picked !== null && $picked !== $slug)) {
            return $this->deny(403, 'ambiguous path');
        }
        $system = HsSystem::query()->where('slug', $slug)->first();
        if ($system === null) {
            return $this->deny(404, 'no such system');
        }
        if ($this->isProtoPath($path, $slug)) {
            // 设计级原型（第 3 批）：nginx alias 直出 workspaces/{slug}/proto/current 的静态文件，
            // 不要求系统已部署、没有上游也没有身份签名；只认会话 cookie（和真系统同一张，Path=/hs/{slug}）。
            $session = $this->sessions->find($system, $request->cookie($this->sessions->cookieName($system)));
            if ($session === null) {
                return $this->deny(401, 'no session');
            }
            if ($this->blockedPath($path) || ! preg_match('#^[A-Za-z0-9._/\-]*$#', substr($path, strlen($this->protoPrefix($slug))))) {
                return $this->deny(403, 'blocked path');
            }

            return response('', 200, ['X-HS-Mode' => 'proto']);
        }
        $upstream = $this->deploy->upstreamOf($system);
        if ($upstream === null) {
            return $this->deny(503, 'not deployed');
        }
        $session = $this->sessions->find($system, $request->cookie($this->sessions->cookieName($system)));
        if ($session === null) {
            return $this->deny(401, 'no session');
        }
        if ($this->blockedPath($path)) {
            HsAudit::record('user', 'gw.block', ['system_id' => $system->id, 'company_id' => $session->company_id, 'user_id' => $session->user_id, 'ip' => $request->header('X-Real-IP')], 'denied', $path);

            return $this->deny(403, 'blocked path');
        }
        $secret = (string) $system->serviceAccount?->identity_secret;
        if ($secret === '') {
            return $this->deny(503, 'no identity secret');
        }
        $headers = $this->signer->headers($secret, $this->sessions->identityOf($session), $method, $uri);
        $headers['X-HS-Upstream'] = $upstream;

        return response('', 200, $headers);
    }

    /** iframe 第一跳：一次性码换会话 cookie，然后 302 到系统首页 */
    public function enter(Request $request, string $slug): BaseResponse
    {
        $system = HsSystem::query()->where('slug', $slug)->first();
        if ($system === null) {
            return response('系统不存在', 404);
        }
        // 登录固定防护（审计 Z-156）：入场码不绑定请求者，攻击者可以把自己的入场链接发给别人，让对方落进攻击者的会话。
        // 正常入场只有一种来路——平台前端（同源）把 enter_url 塞给 iframe；别的站点嵌进来或用户直接点链接，
        // 浏览器会带 Sec-Fetch-Site: cross-site / none。不是 same-origin 就拒绝，且不消耗入场码。
        // 没有改成 POST：iframe 的 src 只能发 GET，改 POST 要前端配合改成表单提交，且挡不住跨站自动提交的表单。
        $site = strtolower(trim((string) $request->header('Sec-Fetch-Site', '')));
        if ((bool) config('hardsys.gateway.enter_same_origin', true) && $site !== '' && $site !== 'same-origin') {
            HsAudit::record('user', 'gw.enter', ['system_id' => $system->id, 'ip' => $request->header('X-Real-IP') ?: $request->ip()], 'denied', $slug, ['reason' => 'cross-site enter', 'site' => mb_substr($site, 0, 20)]);

            return response($this->html('请从平台里打开这个系统', '这个入口只能由平台页面打开，不能直接访问链接。'), 403);
        }
        $realIp = trim((string) $request->header('X-Real-IP', ''));
        $session = $this->sessions->redeemCode($system, (string) $request->query('code', ''), $realIp !== '' ? $realIp : null);
        if ($session === null) {
            HsAudit::record('user', 'gw.enter', ['system_id' => $system->id, 'ip' => $request->ip()], 'denied', $slug, ['reason' => 'bad or used code']);

            return response($this->html('入场码无效或已过期', '请回到平台重新打开这个系统。'), 401);
        }
        HsAudit::record('user', 'gw.enter', ['system_id' => $system->id, 'company_id' => $session->company_id, 'user_id' => $session->user_id, 'ip' => $request->ip()], 'ok', $slug);
        $target = $this->sessions->cookiePath($system).'/';
        $next = (string) $request->query('next', '');
        if ($next !== '' && str_starts_with($next, $target) && ! str_contains($next, "\n")) {
            $target = $next;
        }

        return redirect($target, 302)->withCookie($this->cookie($system, (string) $session->getAttribute('raw_token'), $this->sessions->sessionTtl()));
    }

    public function logout(Request $request, string $slug): BaseResponse
    {
        $system = HsSystem::query()->where('slug', $slug)->first();
        if ($system !== null) {
            $this->sessions->revoke($system, $request->cookie($this->sessions->cookieName($system)));

            return response()->json(['ok' => true])->withCookie($this->cookie($system, '', -3600));
        }

        return response()->json(['ok' => true]);
    }

    private function cookie(HsSystem $system, string $value, int $ttlSeconds): Cookie
    {
        return new Cookie(
            name: $this->sessions->cookieName($system),
            value: $value,
            expire: $ttlSeconds > 0 ? time() + $ttlSeconds : 1,
            path: $this->sessions->cookiePath($system),
            domain: null,
            secure: (bool) config('hardsys.gateway.cookie_secure', false),
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_STRICT,
        );
    }

    private function slugFromUri(string $uri): ?string
    {
        $prefix = rtrim((string) config('hardsys.gateway.path_prefix'), '/');
        if (preg_match('#^'.preg_quote($prefix, '#').'/([a-z][a-z0-9-]{1,19})(/|$|\?)#', $uri, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * 把地址反复解码到不再变化，返回还原后的路径（不含查询串）；中途出现能改变路径层次的写法就返回 null：
     * 点段、双斜杠、反斜杠、分号、控制字符，以及编码过的 . / \ ;。中文、空格、文件名里的 % # 不受影响。
     */
    public function plainPath(string $uri): ?string
    {
        $path = explode('?', $uri, 2)[0];
        for ($i = 0; $i < 10; $i++) {
            if (preg_match('~[;\\\\\x00-\x1f\x7f]|//|/\.{1,2}(?:/|$)|%(?:2[ef]|3b|5c|[01][0-9a-f]|7f)~i', $path) === 1) {
                return null;
            }
            $next = rawurldecode($path);
            if ($next === $path) {
                return $path;
            }
            $path = $next;
        }

        return null;
    }

    /** 原型静态入口前缀：/hs/{slug}/_proto */
    public function protoPrefix(string $slug): string
    {
        return rtrim((string) config('hardsys.gateway.path_prefix'), '/').'/'.$slug.'/_proto';
    }

    private function isProtoPath(string $path, string $slug): bool
    {
        $prefix = $this->protoPrefix($slug);

        return $path === $prefix || str_starts_with($path, $prefix.'/');
    }

    /** 基础 WAF：不该从公网打到沙箱的路径 */
    private function blockedPath(string $path): bool
    {
        $p = strtolower($path);
        if (str_contains($p, '..') || str_contains($p, '%2e%2e') || str_contains($p, "\0")) {
            return true;
        }
        foreach (['/.env', '/.git', '/vendor/', '/storage/', '/composer.', '/artisan', '/hardsys.json', '/.htaccess'] as $bad) {
            if (str_contains($p, $bad)) {
                return true;
            }
        }

        return false;
    }

    private function deny(int $status, string $reason): Response
    {
        return response('', $status, ['X-HS-Deny' => $reason]);
    }

    private function html(string $title, string $body): string
    {
        return '<!doctype html><meta charset="utf-8"><title>'.e($title).'</title><body style="font:14px/1.6 system-ui;padding:40px;color:#333"><h2>'.e($title).'</h2><p>'.e($body).'</p></body>';
    }
}
