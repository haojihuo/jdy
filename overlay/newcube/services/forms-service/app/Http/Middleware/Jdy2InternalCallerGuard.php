<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-044、Z-041）：本服务只该被网关和别的内部服务调用，调用方要带服务间口令声明身份。
 *
 * 原来的问题：请求不带任何头也照常处理（数据权限头缺了就当「不设限」，X-User-Id 缺了就记在 5 号用户名下），
 * 内部路由 /internal/forms/dashboard-query/* 也没有口令，只靠「只监听本机」。
 *
 * 现在：
 *   - 所有 /api/* 请求都要带 X-Internal-Service-Token（.env 的 INTERNAL_SERVICE_TOKEN）；
 *   - 三个「会把数据记在某个人名下」的写入口必须带 X-User-Id，不再默认成 5 号用户；
 *   - 是否拒绝由 INTERNAL_TOKEN_ENFORCE 决定，默认 false：只记一条 warning、请求照常处理（先带后验，
 *     等网关、数据工厂、docgen、AI 发布器都带上口令再打开）；打开后口令没配也拒绝，不放行。
 *
 * 不管的路径：单据生成的内部入口（/internal/docgen/*）有它自己的口令，这里不重复拦。
 */
class Jdy2InternalCallerGuard
{
    /** 这几个入口会用 X-User-Id 当创建人，缺了以前会落到 5 号用户 */
    private const USER_REQUIRED = [
        'api/v1/forms/instances',
        'api/v1/forms/instances/subform-lines',
        'api/v1/forms/designer/definitions',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->path(), '/');
        if (str_starts_with($path, 'api/v1/internal/docgen/')) {
            return $next($request);
        }

        $enforce = (bool) config('jdy2_audit.internal_token_enforce', false);

        $problem = $this->tokenProblem($request);
        if ($problem !== null) {
            if ($enforce) {
                return response()->json([
                    'code' => 'INTERNAL_TOKEN_REQUIRED',
                    'message' => 'internal service token required',
                ], 401);
            }
            $this->warnOnce('forms.internal_token_'.$problem, $request, $path);
        }

        if ($request->isMethod('POST') && in_array($path, self::USER_REQUIRED, true)
            && (int) $request->headers->get('X-User-Id', 0) <= 0) {
            if ($enforce) {
                return response()->json([
                    'code' => 'MISSING_USER_ID',
                    'message' => 'X-User-Id is required',
                ], 422);
            }
            $this->warnOnce('forms.missing_user_id', $request, $path);
        }

        return $next($request);
    }

    /** @return string|null  null 表示口令没问题；否则是问题的名字（进日志，不含口令值） */
    private function tokenProblem(Request $request): ?string
    {
        $expected = (string) config('jdy2_audit.internal_token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($expected === '') {
            return 'not_configured';
        }
        if ($given === '') {
            return 'missing';
        }

        return hash_equals($expected, $given) ? null : 'mismatch';
    }

    /**
     * 同一类问题、同一个路径每分钟只记一条：开关关着的那段时间里，每个请求都可能缺口令，不限流会把日志刷爆。
     * 缓存不可用时退回每次都记（宁可多记）。
     */
    private function warnOnce(string $event, Request $request, string $path): void
    {
        try {
            if (! Cache::add('jdy2:warn:'.$event.':'.sha1($request->method().' '.$path), 1, 60)) {
                return;
            }
        } catch (\Throwable) {
            // 落到下面照常记
        }

        Log::warning($event, [
            'method' => $request->method(),
            'path' => $path,
            'company_id' => (int) $request->headers->get('X-Company-Id', 0),
            'has_user_id' => (int) $request->headers->get('X-User-Id', 0) > 0,
            'has_access_headers' => (string) $request->headers->get('X-Form-Access-Enforce', '') === '1',
            'user_agent' => substr((string) $request->userAgent(), 0, 80),
            'enforce' => false,
        ]);
    }
}
