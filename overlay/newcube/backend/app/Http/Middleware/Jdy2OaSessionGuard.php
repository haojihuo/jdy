<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 公众号自动登录的会话不能再发起绑定（overlay 新增文件，XG，S02-1）。
 *
 * 改密、建企业、绑开放平台微信、退出全部设备这些在 users-service 就拒绝了（TokenPolicy）；
 * 「出一张绑定二维码」是 company-service 的接口，它不认令牌，只看网关给的身份，所以在这里拦。
 * 会话类型来自 /auth/me 的 session_scope（users-service 的 Jdy2IdentityGuard 补的）。
 */
class Jdy2OaSessionGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $me = $request->attributes->get('jdy2_me');
        if (! is_array($me) || ($me['session_scope'] ?? null) !== 'wechat_oa' || $request->isMethodSafe()
            || GatewayIdentity::apiPath($request) !== 'weixin/member-bind/ticket') {
            return $next($request);
        }

        return response()->json(['code' => 'WECHAT_SESSION_LIMITED', 'message' => '这是微信自动登录，不能绑定微信。请用手机号和密码登录后再试'], 403);
    }
}
