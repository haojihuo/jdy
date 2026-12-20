<?php

namespace App\Http\Middleware;

use App\Docgen\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 接口只接受网关转发过来的请求：
 *   - 带对的入站口令（X-Docgen-Gateway-Token，网关从自己的 .env 取，浏览器发来的同名头网关不转发）；
 *   - 带网关按登录状态盖上的 X-Company-Id / X-User-Id。
 * 企业号从这里进 CompanyContext，后面所有查库都限定在这家企业；请求体、查询串里的企业号一概不看。
 */
class RequireGatewayContext
{
    public function __construct(private readonly CompanyContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->fromGateway((string) $request->headers->get('X-Docgen-Gateway-Token', ''))) {
            return response()->json(['code' => 'DOCGEN_FORBIDDEN', 'message' => '只接受网关转发的请求'], 403);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少企业和用户信息'], 401);
        }

        $this->context->set($companyId);
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }

    /**
     * 入站口令对不对。
     *
     * 入站口令（DOCGEN_GATEWAY_TOKEN）和出站口令（DOCGEN_INTERNAL_TOKEN）已经拆开（审计 Z-164）。
     * 网关那边换口令要等 overlay 重新叠加，两边不是同一时刻上线，所以分三种情况：
     *   - 带的是入站口令：放行；
     *   - 带的是旧的共用口令：强制开关没开时放行；本服务已经配了入站口令的话记一条告警（十分钟一条，不含口令），
     *     提醒网关还没换；强制开关打开后拒绝；
     *   - 两把都没配，或者强制开关开着却没配入站口令：一律拒绝，不因为「没配」而放行。
     */
    private function fromGateway(string $given): bool
    {
        if ($given === '') {
            return false;
        }
        $gateway = (string) config('docgen.gateway_token');
        if ($gateway !== '' && hash_equals($gateway, $given)) {
            return true;
        }
        if ((bool) config('docgen.gateway_token_strict')) {
            return false;
        }
        $legacy = (string) config('docgen.internal_token');
        if ($legacy === '' || ! hash_equals($legacy, $given)) {
            return false;
        }
        if ($gateway !== '' && Cache::add('docgen:gateway-token:legacy-warned', 1, 600)) {
            Log::warning('docgen.gateway_token.legacy', ['hint' => '网关还在用旧的共用口令，换成 DOCGEN_GATEWAY_TOKEN 以后再打开 DOCGEN_GATEWAY_TOKEN_STRICT']);
        }

        return true;
    }
}
