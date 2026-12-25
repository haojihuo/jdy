<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\CompanyHold;
use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 到期冻结闸门（overlay 新增文件；契约 product/67 §8）。由 Jdy2CompanyHoldServiceProvider 在开关打开时挂到 api 组，
 * 排在鉴权之后，订阅写守卫、套餐功能、委托、系统关闭、市场授权各闸门之前。
 *
 * 放行：没有登录企业的请求（登录、支付回调、内部接口、公开链接都没有企业身份）、平台企业、下面名单里的路径。
 * 其余一律：冻结 / 清除中 403 COMPANY_FROZEN，已清除 410 COMPANY_RELEASED。伙伴代管会话登录的是客户企业，同样挡。
 */
class Jdy2CompanyHoldGate
{
    public const FROZEN = 'COMPANY_FROZEN';

    public const RELEASED = 'COMPANY_RELEASED';

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = GatewayIdentity::companyId($request);
        $path = GatewayIdentity::apiPath($request);
        if ($companyId <= 0 || $path === null || self::allowed($request->getRealMethod(), $path)) {
            return $next($request);
        }
        $hold = CompanyHold::of($companyId);

        return $hold === null ? $next($request) : self::deny($hold);
    }

    public static function allowed(string $method, string $path): bool
    {
        $method = strtoupper($method);
        if ($method === 'OPTIONS' || GatewayIdentity::pathIn($path, (array) config('jdy2_company_hold.allow_any', []))) {
            return true;
        }

        return in_array($method, ['GET', 'HEAD'], true) && in_array($path, (array) config('jdy2_company_hold.allow_get', []), true);
    }

    public static function deny(string $hold): Response
    {
        [$status, $code, $message] = match ($hold) {
            CompanyHold::RELEASED => [410, self::RELEASED, '该企业的数据已按约定清除，不能恢复。如需继续使用，请重新开通。'],
            'releasing' => [403, self::FROZEN, '服务已停用，数据正在清除，不能恢复。'],
            default => [403, self::FROZEN, '套餐到期未续费，服务已停用，数据还在。请联系贵公司管理员续费，续费后恢复。'],
        };

        return response()->json(['code' => $code, 'message' => $message, 'data' => ['data_hold' => $hold]], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
