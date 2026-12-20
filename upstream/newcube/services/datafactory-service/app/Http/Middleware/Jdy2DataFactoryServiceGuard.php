<?php

namespace App\Http\Middleware;

use App\Models\DfFlow;
use App\Models\DfFlowRun;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 审计修复（overlay 新增文件，由 Jdy2DataFactoryGuardServiceProvider 挂到 api 组）：datafactory-service 自己的入口守卫。
 *
 * 网关那一层（Jdy2DataFactoryGuard）管「这个人能不能用数据工厂」；这里管「这个请求动的是不是自己企业的东西」，
 * 以及只该由内部调用的入口。两层互不依赖，绕过网关直连本服务时这里仍然生效。
 *
 *   Z-020 / Z-082 / Z-151：上游多个按 flowId 的接口（画布缓存、运行状态轮询、草稿）不校验数据流归属，
 *                          flowId 是全局自增，换个数字就读到别家企业的。这里统一在进控制器之前核对。
 *   Z-041：/internal/*（仪表盘取数）只靠「名字叫 internal」保护，补上服务间口令。
 *   Z-154 / Z-152 / Z-043：调试接口（缺省一律 404，带不带内部口令都一样）、不可用的直传分支、连接测试限速。
 */
class Jdy2DataFactoryServiceGuard
{
    /**
     * 只用于联调：探针会在租户库建表写数，数据源 test 返回完整模型。
     * 第二轮（R1-03）：原来是「带内部口令才放行」，但网关给所有发往本服务的请求都带了有效口令，
     * 等于经网关来的请求这一道不起作用。改成单独的开关 DF_DEBUG_ROUTES_ENABLED，缺省关，关着就一律 404，和口令无关。
     */
    private const DEBUG_URIS = ['tenant/self-crud-probe', 'data-sources/test'];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $uri = (string) ($route?->uri() ?? '');
        if (! str_starts_with($uri, 'api/v1/')) {
            return $next($request);
        }
        $uri = substr($uri, strlen('api/v1/'));

        if (str_starts_with($uri, 'internal/')) {
            if (! $this->hasValidInternalToken($request)) {
                $enforce = (bool) config('jdy2_df.internal_token_enforce', false);
                Log::warning('jdy2.datafactory_service_guard.internal_token_missing', [
                    'uri' => $uri,
                    'has_token' => (string) $request->headers->get('X-Internal-Service-Token', '') !== '',
                    'configured' => (string) config('jdy2_df.internal_token', '') !== '',
                    'enforce' => $enforce,
                    'ip' => $request->ip(),
                ]);
                if ($enforce) {
                    return response()->json(['message' => 'Forbidden'], 403);
                }
            }

            return $next($request);
        }

        if (in_array($uri, self::DEBUG_URIS, true) && ! (bool) config('jdy2_df.debug_routes_enabled', false)) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $operatorId = (int) ($request->headers->get('X-Operator-Id') ?: $request->headers->get('X-User-Id', 0));

        // 直传文件：网关对 POST 一律按 JSON 转发，文件根本到不了这里；能带着文件打到这个分支的只有绕过网关的请求
        if ($uri === 'file-import/upload' && $request->hasFile('file')) {
            return response()->json([
                'ok' => false,
                'message' => '请先上传到文件服务，再提交 oss_file_id',
                'errors' => ['file' => ['不支持直接上传文件，请提交 oss_file_id']],
            ], 422);
        }

        // 连接测试 / 新建 / 修改都会真的去连一次对方主机，按人限速，免得被拿来扫端口、试口令
        if (in_array($uri, ['connections/test', 'connections', 'connections/{connectionId}'], true)
            && in_array($request->method(), ['POST', 'PUT'], true)) {
            $key = 'jdy2:df-conn:'.$companyId.':'.$operatorId;
            $perMinute = (int) config('jdy2_df.connection_test_per_minute', 20);
            if (RateLimiter::tooManyAttempts($key, $perMinute)) {
                return response()->json(['ok' => false, 'message' => '操作太频繁，请稍后再试', 'data' => null], 429);
            }
            RateLimiter::hit($key, 60);
        }

        // 数据流归属。缺企业头的请求后面的 ensure.default.company.id.header 会回 400，这里不重复判断。
        $flowId = $route?->parameter('flowId');
        if ($flowId !== null && $companyId > 0) {
            $flowId = (int) $flowId;
            $owned = $flowId > 0 && DfFlow::query()->where('id', $flowId)->where('company_id', $companyId)->exists();
            if (! $owned) {
                return $this->notFound();
            }

            $logId = $route?->parameter('logId');
            if ($logId !== null) {
                $belongs = (int) $logId > 0
                    && DfFlowRun::query()->where('id', (int) $logId)->where('flow_id', $flowId)->exists();
                if (! $belongs) {
                    return $this->notFound();
                }
            }

            if ($uri === 'flows/{flowId}/draft' && $request->isMethod('POST')) {
                $maxKb = (int) config('jdy2_df.draft_max_kb', 2048);
                $length = (int) $request->headers->get('Content-Length', 0);
                if ($length <= 0) {
                    $length = strlen((string) $request->getContent());
                }
                if ($length > $maxKb * 1024) {
                    return response()->json(['ok' => false, 'message' => '草稿内容过大，无法自动保存'], 413);
                }
            }
        }

        return $next($request);
    }

    /** 契约 2.1：X-Internal-Service-Token，hash_equals 比对；配置为空视为无效。 */
    private function hasValidInternalToken(Request $request): bool
    {
        $expected = (string) config('jdy2_df.internal_token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');

        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }

    private function notFound(): Response
    {
        return response()->json(['ok' => false, 'message' => '未找到'], 404);
    }
}
