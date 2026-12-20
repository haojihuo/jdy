<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Jdy2DelegationController;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Jdy2\Delegation\DelegateGrants;
use App\Support\Jdy2\Delegation\DelegateTokenPolicy;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：两处不改上游代码、只在请求两端加的钩子（全局中间件）。
 *
 * 1. GET /api/v1/auth/me 成功时：如果这枚 token 是委托 token，在返回体里加 delegate 块
 *    （网关据此写 request attribute jdy2_delegate；前端据此显示横幅）。普通 token 返回体一个字节不变。
 * 2. POST /api/v1/user-companies/ensure、ensure-batch：目标是沙箱企业时 409（G 包的需求，P5 R6）——
 *    沙箱里镜像了客户的成员（有 user_id 但不该能登录），谁给它们建了 user_companies 谁就能用普通登录进沙箱。
 */
class Jdy2DelegationHooks
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->is('api/v1/user-companies/ensure', 'api/v1/user-companies/ensure-batch')) {
            $companyId = (int) $request->input('company_id', 0);
            try {
                $sandbox = DelegateGrants::isSandboxCompany($companyId);
            } catch (Throwable $e) {
                // 表还没迁移等：不能因为本功能未就绪挡住全部加成员；记一条，按「不是沙箱」处理
                Log::warning('jdy2.delegation.sandbox_check_failed', ['error' => $e->getMessage()]);
                $sandbox = false;
            }
            if ($sandbox) {
                return response()->json([
                    'code' => 'SANDBOX_COMPANY_MEMBERS_FORBIDDEN',
                    'message' => '沙箱企业不能添加普通成员，只能通过委托身份进入',
                ], 409);
            }
        }

        $response = $next($request);

        if ($request->isMethod('GET') && $request->is('api/v1/auth/me') && $response instanceof JsonResponse
            && $response->getStatusCode() === 200) {
            $this->appendDelegateBlock($request, $response);
        }

        return $response;
    }

    private function appendDelegateBlock(Request $request, JsonResponse $response): void
    {
        $bearer = $request->bearerToken();
        if (! is_string($bearer) || $bearer === '') {
            return;
        }
        $model = Sanctum::$personalAccessTokenModel;
        $token = $model::findToken($bearer);
        if (! $token instanceof PersonalAccessToken) {
            return;
        }
        $delegationId = DelegateTokenPolicy::delegationIdOf($token);
        if ($delegationId <= 0) {
            return;
        }
        $user = $token->tokenable;
        if (! $user instanceof User) {
            return;
        }
        $grant = DelegateGrants::activeGrant((int) $user->id, $delegationId, (int) $token->company_id);
        $data = $response->getData(true);
        if (! is_array($data)) {
            return;
        }
        if ($grant === null) {
            // 走到这里说明鉴权刚过、授权就在这一瞬间失效了：宁可回 401，也不能返回一个没有委托标记的「普通」身份
            $response->setStatusCode(401);
            $response->setData(['message' => '委托授权已失效']);

            return;
        }
        $data['delegate'] = Jdy2DelegationController::delegateBlock(
            $grant,
            $user,
            $token->expires_at !== null ? Carbon::parse($token->expires_at) : null
        );
        $response->setData($data);
    }
}
