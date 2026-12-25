<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\PlansEngineController;
use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台套餐只允许平台企业改（overlay 新增文件；公测差距分析 P0 #2）。
 *
 * 上游 /api/v1/plans* 由 PlansEngineController 转发到 rules-service，前面只有 users.service.token.auth +
 * subscription.write.guard，再加控制器里的「当前企业超管」判断 —— 任何一家企业的超管都能 POST/PUT/DELETE 平台套餐，
 * 现在套餐里挂了 AI 额度（ai_traffic_quota），这个口子等于能自己给自己加额度，必须堵上。
 *
 * 规则：对 api/v1/plans、api/v1/plans/{id} 的非 GET 请求，取 company-service 订阅快照（与上游写守卫同一个缓存键），
 * is_platform !== true → 403 PLATFORM_ONLY；快照取不到 → 503（这里故意 fail-closed：平台套餐写操作很少，宁可让平台管理员重试）。
 * 读接口不动：企业侧套餐中心 / 平台页都要读。
 *
 * 由 PlanCenterBridgeServiceProvider 挂进 api 组并通过 middlewarePriority 排到 users.service.token.auth 之后，进来时已有 company_id。
 */
class RestrictPlatformPlanWrites
{
    public const ERROR_CODE = 'PLATFORM_ONLY';

    private const CACHE_TTL_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isPlanWrite($request)) {
            return $next($request);
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return response()->json(['code' => self::ERROR_CODE, 'message' => '请先进入企业'], 401);
        }

        $snapshot = $this->snapshot($companyId, (int) $request->attributes->get('user_id', 0));
        if ($snapshot === null) {
            return response()->json(['code' => 'PLAN_GUARD_UNAVAILABLE', 'message' => '套餐服务暂不可用，请稍后重试'], 503);
        }

        if (($snapshot['is_platform'] ?? false) !== true) {
            Log::warning('plans.write_denied_non_platform', [
                'company_id' => $companyId,
                'user_id' => (int) $request->attributes->get('user_id', 0),
                'method' => $request->method(),
                'path' => $request->path(),
            ]);

            return response()->json(['code' => self::ERROR_CODE, 'message' => '套餐配置仅平台管理员可操作'], 403);
        }

        return $next($request);
    }

    private function isPlanWrite(Request $request): bool
    {
        if (in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        // 用和路由同样解码过的路径比（没解码的 path() 会漏掉 pl%61ns、plans/%31），再按路由实际命中的控制器兜底
        return preg_match('#^plans(?:/|$)#i', (string) GatewayIdentity::apiPath($request)) === 1
            || str_starts_with((string) $request->route()?->getActionName(), PlansEngineController::class.'@');
    }

    /** @return array<string, mixed>|null */
    private function snapshot(int $companyId, int $userId): ?array
    {
        // 与上游 EnforceCompanySubscriptionWriteGuard::cacheKey 相同的键，订阅变化时上游会一起清掉
        $cacheKey = 'company_subscription_snapshot:'.$companyId;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return null;
        }

        try {
            $headers = ['Accept' => 'application/json', 'X-Company-Id' => (string) $companyId];
            if ($userId > 0) {
                $headers['X-User-Id'] = (string) $userId;
            }
            $r = Http::timeout(5)->withHeaders($headers)->get($base.'/api/v1/companies/me/subscription');
            $body = $r->json();
            if (! $r->successful() || ! is_array($body)) {
                Log::warning('plans.guard_snapshot_failed', ['company_id' => $companyId, 'status' => $r->status()]);

                return null;
            }
            Cache::put($cacheKey, $body, self::CACHE_TTL_SECONDS);

            return $body;
        } catch (\Throwable $e) {
            Log::warning('plans.guard_snapshot_exception', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
