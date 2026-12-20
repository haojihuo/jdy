<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 7 节必修漏洞 3、4）：公众号自动登录三个公开接口的门。
 * 由 99r 补丁挂在 authorize-url / oa-login / oa-bindlogin 的路由上。
 *
 *  - 企业没有在向导里扫码测过并打开自动登录的，一律拒绝。是否打开由 company-service 现算（换过密钥就算关），这里不缓存。
 *  - authorize-url 多认一种情况：带着向导第 5 步的测试票据（test_ticket）。票据只能换授权地址，不能登录。
 *  - authorize-url 的 redirect_uri 只能是本站 /m/ 下的地址：否则别人可以用本企业的公众号把授权结果引到自己的网站。
 *  - 问不到 company-service 时拒绝（503）：手机端本来就会退回手机号登录。
 */
class Jdy2WeixinOaGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $companyId = filter_var($request->input('company_id'), FILTER_VALIDATE_INT);
        if ($companyId === false || $companyId <= 0) {
            return $next($request); // 交给控制器报参数错
        }
        $authorize = $request->is('api/v1/auth/wechat/authorize-url');
        if ($request->is('api/v1/auth/wechat/oa-bindlogin')) {
            $mobile = $request->input('mobile');
            // 密码错误锁按手机号计数，所以这里只认一种写法：全角数字之类在库里能匹配到同一个人，却会另算一个计数
            if (is_string($mobile) && trim($mobile) !== '' && preg_match('/^1\d{10}$/D', trim($mobile)) !== 1) {
                return response()->json(['code' => 'WECHAT_MOBILE_FORMAT', 'message' => '请输入 11 位手机号', 'errors' => ['mobile' => ['请输入 11 位手机号']]], 422);
            }
        }

        $ticket = $authorize && is_string($request->input('test_ticket')) ? (string) $request->input('test_ticket') : '';
        $gate = $this->ask($companyId, $ticket);
        if ($gate === null) {
            return self::refuse('WECHAT_OA_LOGIN_UNAVAILABLE', '微信自动登录暂时用不了。', 503);
        }
        if (($gate['login_enabled'] ?? null) !== true && ! ($authorize && ($gate['ticket_ok'] ?? null) === true)) {
            return $ticket !== ''
                ? self::refuse('TICKET_EXPIRED', '这个二维码已经失效了（用过一次，或者超过 10 分钟）。', 403, '回到电脑点「换一张二维码」，用微信再扫一次。')
                : self::refuse('WECHAT_OA_LOGIN_DISABLED', '这家企业没有打开微信自动登录。', 403);
        }
        if ($authorize && ! self::isOwnH5((string) (is_string($request->input('redirect_uri')) ? $request->input('redirect_uri') : ''), (string) ($gate['site'] ?? ''))) {
            Log::warning('jdy2.weixin_gate.redirect_refused', ['company_id' => $companyId]);

            return self::refuse('WECHAT_REDIRECT_NOT_ALLOWED', '这个网址不是系统的手机端地址，不能用微信自动登录。', 422, '请从公众号菜单，或者「手机端入口」的二维码重新进入。');
        }

        return $next($request);
    }

    /** 同协议、同主机、同端口，路径在 /m/ 下。浏览器和 PHP 对怪写法的理解不一样，所以怪写法直接不认 */
    public static function isOwnH5(string $uri, string $site): bool
    {
        if ($site === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $uri) === 1) {
            return false;
        }
        $u = parse_url($uri);
        $s = parse_url($site);
        if (! is_array($u) || ! is_array($s) || empty($u['host']) || empty($s['host']) || isset($u['user']) || isset($u['pass'])) {
            return false;
        }
        $origin = static function (array $p): array {
            $scheme = strtolower((string) ($p['scheme'] ?? ''));

            return [$scheme, strtolower((string) $p['host']), (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80))];
        };
        $path = (string) ($u['path'] ?? '');

        return $origin($u) === $origin($s)
            && in_array($origin($u)[0], ['http', 'https'], true)
            && str_starts_with($path, rtrim((string) ($s['path'] ?? ''), '/').'/m/')
            && ! str_contains($path, '..') && ! str_contains($path, '%') && ! str_contains($path, '//');
    }

    /** @return array<string, mixed>|null */
    private function ask(int $companyId, string $ticket): ?array
    {
        $base = rtrim((string) config('services.company.url', ''), '/');
        if ($base === '') {
            return null;
        }
        try {
            $r = Http::timeout(5)->acceptJson()->withHeaders(['X-Company-Id' => (string) $companyId])
                ->post($base.'/api/v1/internal/weixin-bind/gate', ['ticket' => $ticket]);
        } catch (Throwable) {
            $r = null;
        }
        $json = $r?->successful() ? $r->json() : null;
        if (! is_array($json)) {
            Log::warning('jdy2.weixin_gate.company_unavailable', ['company_id' => $companyId, 'status' => $r?->status()]);

            return null;
        }

        return $json;
    }

    private static function refuse(string $code, string $message, int $status, string $action = '请用手机号和密码登录。'): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'action' => $action], $status);
    }
}
