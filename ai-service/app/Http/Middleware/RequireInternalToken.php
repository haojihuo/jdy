<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部回报接口（import-runs / sync-runs / demo-runs / demo-data/rows / internal/*）只认 X-Ai-Internal-Token。
 *
 * 调用方：本服务发布器回环（AiRunClient）、网关（托管系统清单 / 套餐中心用量）、hardsys 控制面（用量回报）。
 * 以前这条检查写在 AiAccessControl 里按请求路径前缀判断，`%69nternal` 这类编码能绕过去（审计 Z-023）；
 * 现在内部路由单独成组挂这个中间件，「是不是内部接口」由路由分组决定，和请求路径长什么样无关。
 *
 * atomic.acl_enabled=false 时跳过 —— 那个开关只在 phpunit 里关（老用例直接打接口不带任何凭证），
 * 行为与原来的 AiAccessControl 保持一致；生产环境必须为 true。
 */
class RequireInternalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        // 平台头只允许 AiAccessControl 盖，内部接口上一律丢弃
        $request->headers->remove('X-Platform-Company');

        if (! (bool) config('atomic.acl_enabled', true)) {
            return $next($request);
        }

        $expected = (string) config('atomic.internal_token');
        $given = (string) $request->headers->get('X-Ai-Internal-Token', '');
        // 没配口令 = 一律拒绝，不能因为漏配就放行
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return ApiError::json('AI_INTERNAL_ONLY', 'api.forbidden', 403);
        }

        return $next($request);
    }
}
