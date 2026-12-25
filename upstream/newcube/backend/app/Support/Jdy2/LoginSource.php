<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * 登录请求从哪来（overlay 新增文件，XG）：客户端 IP 和设备号，转给 users-service 的 LoginGuard 按来源数输错次数。
 *
 * 设备号是网关发的随机数，放在只有登录接口能读到的 Cookie 里，登录成功才下发。它不是登录凭证：
 * 拿到它也登不了谁，只说明「这台设备上本人登录过」，别人故意输错密码时不会连累这台设备。
 * 小程序不存 Cookie，没有设备号就按网络认。
 */
final class LoginSource
{
    private const COOKIE = 'jdy2_dev';

    private const ATTRIBUTE = 'jdy2_login_source';

    public static function attach(Request $request): void
    {
        $given = $request->cookies->get(self::COOKIE);
        $request->attributes->set(self::ATTRIBUTE, is_string($given) && preg_match('/^[a-f0-9]{48}$/', $given) === 1 ? $given : bin2hex(random_bytes(24)));
    }

    /** @return array<string, string> 只有登录类入口才有 */
    public static function headers(Request $request): array
    {
        $device = $request->attributes->get(self::ATTRIBUTE);

        return is_string($device) ? ['X-Jdy2-Client-Ip' => (string) $request->ip(), 'X-Jdy2-Device' => $device] : [];
    }

    public static function remember(Request $request, Response $response): void
    {
        $device = $request->attributes->get(self::ATTRIBUTE);
        if (is_string($device) && $response->isSuccessful()) {
            $response->headers->setCookie(Cookie::create(self::COOKIE, $device, time() + 7776000, '/api/v1/auth', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));
        }
    }
}
