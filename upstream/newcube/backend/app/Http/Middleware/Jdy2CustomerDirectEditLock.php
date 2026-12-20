<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 上游「客户管理」的四个直改接口停用（overlay 新增文件）：
 *   POST platform/customers/{id}/change-plan、extend-period，PUT platform/customers/{id}/suspend、restore。
 *
 * 这四个接口一个人点一下就生效，绕过了客户中心「发起 → 二次验证 → 另一人复核 → 执行」的流程，
 * 也不写计费订阅（改完套餐名变了、额度没变）。同样的操作客户中心「运维」页签都有，统一走那边。
 * 服务之间的调用（billing / custops → company-service）不经过网关，不受影响；读接口、跟进、合同不拦。
 *
 * 由 CustopsBridgeServiceProvider 挂进 api 组。jdy2_custops.direct_edit_lock（CUSTOMER_DIRECT_EDIT_LOCK）缺省 true。
 */
class Jdy2CustomerDirectEditLock
{
    public const ERROR_CODE = 'CUSTOMER_REVIEW_REQUIRED';

    private const ACTIONS = ['change-plan' => '更换套餐', 'extend-period' => '修改使用时间', 'suspend' => '暂停', 'restore' => '恢复'];

    public function handle(Request $request, Closure $next): Response
    {
        $action = $this->lockedAction($request);
        if ($action === null || ! (bool) config('jdy2_custops.direct_edit_lock', true)) {
            return $next($request);
        }

        Log::warning('jdy2.customer_direct_edit_blocked', [
            'company_id' => (int) $request->attributes->get('company_id', 0),
            'user_id' => (int) $request->attributes->get('user_id', 0),
            'path' => $request->path(),
        ]);

        return response()->json([
            'code' => self::ERROR_CODE,
            'message' => '「'.self::ACTIONS[$action].'」需要双人复核，请到「客户中心 → 该企业 → 运维」发起申请',
        ], 403);
    }

    private function lockedAction(Request $request): ?string
    {
        if (in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        $path = trim(rawurldecode($request->path()), '/');

        return preg_match('#^api/v1/platform/customers/[^/]+/(change-plan|extend-period|suspend|restore)$#', $path, $m) === 1 ? $m[1] : null;
    }
}
