<?php

namespace App\Http\Middleware;

use App\Services\BridgePlan\BridgePlanClient;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 契约 v1.2 §4.5 TENANT_PLAN 的执行侧（overlay 新增文件，由 PlanCenterBridgeServiceProvider 挂到 api 组，并通过 middlewarePriority
 * 排在 users.service.token.auth 之后，这样进来时已有 company_id）：
 *
 *  1. 已绑定普惠智巡且被锁定（套餐非 ACTIVE / 未持有 lowcode 能力）的企业：写请求一律 403，
 *     响应与上游 EnforceCompanySubscriptionWriteGuard 同形（code=SUBSCRIPTION_EXPIRED），前端已有的只读提示 / 弹窗直接复用。
 *  2. GET /api/v1/companies/me/subscription 的响应：锁定时改写 readonly=true、status=expired|frozen、plan_name / expires_at 用普惠智巡的，
 *     前端顶部只读横幅、请求前拦截都跟着生效；未锁定但已绑定的只加 bridge_managed=true。
 *
 * 桥未配置 / 不可达 → 放行（fail-open，与上游守卫一致）。
 */
class EnforceBridgePlanLock
{
    public const ERROR_CODE = 'SUBSCRIPTION_EXPIRED';

    private const SUBSCRIPTION_PATH = 'api/v1/companies/me/subscription';

    public function handle(Request $request, Closure $next): Response
    {
        if (! BridgePlanClient::configured()) {
            return $next($request);
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return $next($request);
        }
        $path = ltrim($request->path(), '/');

        if ($this->isWrite($request) && ! $this->skipWrite($path)) {
            $info = BridgePlanClient::lookup($companyId);
            if ($info !== null && $info['bound'] && $info['locked']) {
                return $this->locked($info);
            }
        }

        $response = $next($request);

        if ($request->isMethod('GET') && $path === self::SUBSCRIPTION_PATH && $response instanceof JsonResponse && $response->getStatusCode() === 200) {
            $info = BridgePlanClient::lookup($companyId);
            if ($info !== null && $info['bound']) {
                $data = $response->getData(true);
                if (is_array($data) && empty($data['is_platform'])) {
                    $response->setData($this->rewriteSnapshot($data, $info));
                }
            }
        }

        return $response;
    }

    private function isWrite(Request $request): bool
    {
        return ! in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    private function skipWrite(string $path): bool
    {
        return str_starts_with($path, 'api/v1/auth')
            || str_starts_with($path, 'api/v1/platform/')
            || str_starts_with($path, 'api/v1/plan-center')
            || $path === self::SUBSCRIPTION_PATH;
    }

    /** @param array<string, mixed> $info */
    private function locked(array $info): JsonResponse
    {
        $plan = is_array($info['plan'] ?? null) ? $info['plan'] : [];
        $status = self::uiStatus($info);
        $message = '套餐由普惠智巡统一管理：'.(string) ($info['lock_message'] ?? '机构套餐当前不可用').'。系统已切换为只读模式。';

        return response()->json([
            'code' => self::ERROR_CODE,
            'message' => $message,
            'data' => [
                'status' => $status,
                'expires_at' => $plan['end_at'] ?? null,
                'grace_ends_at' => null,
                'remaining_days' => 0,
                'readonly' => true,
                'bridge_locked' => true,
                'bridge_lock_reason' => $info['lock_reason'] ?? null,
                'managed_by' => $info['managed_by'] ?? '普惠智巡',
            ],
        ], 403);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $info
     * @return array<string, mixed>
     */
    private function rewriteSnapshot(array $data, array $info): array
    {
        $plan = is_array($info['plan'] ?? null) ? $info['plan'] : [];
        $data['bridge_managed'] = true;
        $data['managed_by'] = $info['managed_by'] ?? '普惠智巡';
        $data['bridge_locked'] = (bool) $info['locked'];
        if (! empty($plan['plan_name'])) {
            $data['plan_name'] = (string) $plan['plan_name'].'（'.($info['managed_by'] ?? '普惠智巡').'）';
        }
        if (! empty($plan['plan_code'])) {
            $data['plan_code'] = (string) $plan['plan_code'];
        }
        if (array_key_exists('end_at', $plan)) {
            $data['expires_at'] = $plan['end_at'];
            $data['remaining_days'] = self::remainingDays($plan['end_at']);
        }
        if ($info['locked']) {
            $data['readonly'] = true;
            $data['status'] = self::uiStatus($info);
            $data['remaining_days'] = 0;
            $data['grace_ends_at'] = null;
            $data['bridge_lock_reason'] = $info['lock_reason'] ?? null;
            $data['bridge_lock_message'] = $info['lock_message'] ?? null;
        }

        return $data;
    }

    /** 前端只认 expired / frozen 两种只读文案：套餐到期 → expired，其它（未开通 lowcode / 无套餐）→ frozen */
    private static function uiStatus(array $info): string
    {
        return ($info['lock_reason'] ?? '') === 'PLAN_EXPIRED' ? 'expired' : 'frozen';
    }

    private static function remainingDays(mixed $endAt): ?int
    {
        if (! is_string($endAt) || trim($endAt) === '') {
            return null;
        }
        $ts = strtotime($endAt);
        if ($ts === false) {
            return null;
        }

        return max(0, (int) ceil(($ts - time()) / 86400));
    }
}
