<?php

namespace App\Http\Concerns;

use App\Acl\AclService;
use App\Models\AiGenSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;

/**
 * 租户上下文取自网关透传的请求头。原子服务不自己解 token。
 */
trait ResolvesRequestContext
{
    protected function companyId(Request $request): int
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);

        if ($companyId <= 0) {
            throw new HttpResponseException(
                ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422)
            );
        }

        return $companyId;
    }

    protected function userId(Request $request): int
    {
        return max(0, (int) $request->headers->get('X-User-Id', 0));
    }

    /**
     * 当前请求是不是来自平台公司。
     *
     * 平台内置的专家与知识包全租户共享，只有平台公司能改。谁是平台公司由网关
     * 判定（它才拿得到 system_config），这里只认这个头 —— 原子服务不直连租户库。
     */
    protected function isPlatformCompany(Request $request): bool
    {
        return $request->headers->get('X-Platform-Company') === '1';
    }

    /**
     * 管理员专属动作在控制器里再判一次角色（审计 Z-023 的纵深防御）。
     *
     * AiAccessControl 已经按路由判过一次；这里不依赖任何路径判断，只看它写在请求上的 ai_role。
     * 中间件没跑到（路由被挂错分组、角色没解析出来）时 ai_role 不存在，按「无权限」拒绝。
     * atomic.acl_enabled=false（仅 phpunit）时与中间件一样整体跳过。
     */
    protected function requireAiCapability(Request $request, string $action, string $message): void
    {
        if (! (bool) config('atomic.acl_enabled', true)) {
            return;
        }

        $role = (string) $request->attributes->get('ai_role', AclService::ROLE_NONE);
        if (! AclService::allows($role, $action)) {
            throw new HttpResponseException(
                response()->json(['code' => 'AI_FORBIDDEN', 'message' => $message], 403)
            );
        }
    }

    /**
     * 按公司隔离取会话。跨公司访问一律当作不存在，不泄漏会话是否存在。
     */
    protected function findSession(Request $request, int $sessionId): AiGenSession
    {
        $session = AiGenSession::query()
            ->where('company_id', $this->companyId($request))
            ->whereKey($sessionId)
            ->first();

        if ($session === null) {
            throw new HttpResponseException(
                ApiError::json('SESSION_NOT_FOUND', 'ai.session_not_found', 404)
            );
        }

        return $session;
    }
}
