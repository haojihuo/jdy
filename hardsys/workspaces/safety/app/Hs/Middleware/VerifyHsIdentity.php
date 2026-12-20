<?php

namespace App\Hs\Middleware;

use App\Hs\Identity;
use App\Hs\IdentityVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 每个业务请求都要有网关签名身份（ai-locked）。没有 / 不对 / 过期 → 401，并不说明具体原因。
 * 单测与本地开发可配置 hs.identity.dev_user 伪造身份（生产 env-file 不会写这个键）。
 */
final class VerifyHsIdentity
{
    public function __construct(private readonly IdentityVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $reason = null;
        $identity = $this->verifier->fromRequest($request, $reason);

        if ($identity === null && app()->environment('local', 'testing') && is_array($dev = config('hs.identity.dev_user'))) {
            $identity = new Identity(
                userId: (int) ($dev['user_id'] ?? 1),
                companyId: (int) ($dev['company_id'] ?? config('hs.company_id')),
                name: (string) ($dev['name'] ?? 'dev'),
                level: (string) ($dev['level'] ?? Identity::LEVEL_SUPER),
                deptIds: array_map('intval', (array) ($dev['dept_ids'] ?? [])),
                primaryDeptId: isset($dev['primary_dept_id']) ? (int) $dev['primary_dept_id'] : null,
            );
        }

        if ($identity === null) {
            return response()->json(['code' => 'HS_UNAUTHENTICATED', 'message' => '请从津点云平台进入本系统'], 401)
                ->header('X-HS-Deny', (string) $reason);
        }
        if (config('hs.company_id') > 0 && $identity->companyId !== (int) config('hs.company_id')) {
            return response()->json(['code' => 'HS_UNAUTHENTICATED', 'message' => '企业不匹配'], 401);
        }

        app()->instance(Identity::class, $identity);
        $request->attributes->set('hs.identity', $identity);

        return $next($request);
    }
}
