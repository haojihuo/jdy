<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\Jdy2LogSpool;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：成员被移除、改角色、重新加入时，company-service 会收回他的旧授权，
 * 收回了哪些写在响应的 revoked_grants 里。这里每人记一条企业操作日志，管理员在「操作日志」里看得到，需要时照着重新授权。
 */
class Jdy2RevokedGrantsAudit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->isMethodSafe() || $response->getStatusCode() >= 300 || ! str_contains((string) $response->getContent(), '"revoked_grants"')) {
            return $response;
        }
        $body = json_decode((string) $response->getContent(), true);
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        foreach (is_array($body['revoked_grants'] ?? null) ? $body['revoked_grants'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            Jdy2LogSpool::record('audit', [
                'module' => 'org',
                'action' => 'member.grants_revoked',
                'result' => 'success',
                'side' => 'tenant',
                'level' => 2,
                'company_id' => $companyId,
                'actor_user_id' => $userId,
                'actor_company_id' => $companyId,
                'target_type' => 'member',
                'target_id' => (string) ($row['user_id'] ?? ''),
                'method' => $request->getMethod(),
                'route' => '/'.ltrim($request->path(), '/'),
                'status' => $response->getStatusCode(),
                'diff' => array_intersect_key($row, array_flip(['display_name', 'reason', 'perm_groups', 'systems', 'publish_scopes', 'menus'])),
            ]);
        }

        return $response;
    }
}
