<?php

namespace App\Http\Middleware;

use App\Domain\SystemColumns\SystemColumnService;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Delegation\DelegateMembers;
use App\Support\Jdy2\Delegation\DelegateScope;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托请求在 company-service 这一层的范围裁剪（全局中间件）。
 *
 * 只处理带 X-Delegate-Id 的请求。这个头只由网关写（网关对浏览器带来的同名头一律剥掉，只给委托 token 的请求加上），
 * 而且这里还要求 (X-Company-Id, X-User-Id, X-Delegate-Id) 对得上一条有效的影子成员登记，对不上一律 403 —— 头本身不能提权。
 * 不带这个头的请求一个字节不变。
 *
 * 生产（数据维护）模式下：
 *   - 系统列表 / 可访问系统：裁到委托范围内；可搭建系统：空；单个系统：范围外 404；
 *   - 栏目树（tree / visible-tree）：只留范围内的栏目（与上游按发布范围裁剪用同一个方法）；
 *   - publish/effective-access：按「栏目 × 操作」回答，不读客户的发布配置；范围外 403；
 *   - 范围外系统下的任何接口 403；任何结构写操作 403（生产里委托人不能动结构，只能动数据，数据走 forms-service）。
 * 两种模式都拒绝：组织 / 管理员权限 / 员工菜单授权 / 企业资料的写操作，系统访问成员的写操作，删除系统（P5 §5.1「永不可委托」）。
 */
class Jdy2DelegationScopeGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $delegationId = (int) $request->headers->get('X-Delegate-Id', 0);
        if ($delegationId <= 0 || ! $request->is('api/v1/*') || $request->is('api/v1/internal/*')) {
            return $next($request);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        try {
            $row = DelegateMembers::active($companyId, $userId, $delegationId);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.scope_lookup_failed', ['error' => $e->getMessage()]);

            return self::deny('委托范围暂时无法核对，请稍后重试', 503, 'DELEGATE_CONTEXT_UNAVAILABLE');
        }
        if ($row === null) {
            return self::deny('委托身份无效或已结束', 403, 'DELEGATE_CONTEXT_INVALID');
        }
        $scope = DelegateMembers::scopeOf($row);
        $path = substr($request->decodedPath(), strlen('api/v1/')); // 和路由匹配用同一个（解码后的）路径，否则编码过的地址能绕过
        $method = strtoupper($request->method());
        $isRead = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        // 两种模式都永不可委托的写操作
        if (! $isRead && (preg_match('#^(org|admin-perm|member-menu-grants|companies|company-cert|weixin)(/|$)#', $path) === 1
            || preg_match('#^system-apps/\d+/access-members$#', $path) === 1
            || ($method === 'DELETE' && preg_match('#^system-apps/\d+$#', $path) === 1))) {
            return self::deny('委托人员不能进行这项操作', 403, 'DELEGATE_FORBIDDEN');
        }

        if ($scope->isSandbox()) {
            return $next($request);
        }

        return $this->production($request, $next, $scope, $companyId, $path, $isRead);
    }

    private function production(Request $request, Closure $next, DelegateScope $scope, int $companyId, string $path, bool $isRead): Response
    {
        if (! $isRead && preg_match('#^(system-apps|columns|form-designer)(/|$)#', $path) === 1) {
            return self::deny('数据维护委托不能修改系统结构', 403, 'DELEGATE_FORBIDDEN');
        }

        if ($isRead && ($path === 'system-apps' || $path === 'system-apps/accessible')) {
            $response = $next($request);
            if ($response instanceof JsonResponse && $response->getStatusCode() === 200) {
                $data = $response->getData(true);
                if (is_array($data) && array_is_list($data)) {
                    $response->setData($scope->filterSystems($data));
                }
            }

            return $response;
        }
        if ($isRead && $path === 'system-apps/designable') {
            return response()->json([]);
        }

        if (preg_match('#^system-apps/(\d+)(?:/(.*))?$#', $path, $m) === 1) {
            $systemId = (int) $m[1];
            $rest = (string) ($m[2] ?? '');
            if (! $scope->hasSystem($systemId)) {
                return $rest === '' ? self::deny('未找到', 404, 'NOT_FOUND') : self::deny('该系统不在委托范围内', 403, 'DELEGATE_OUT_OF_SCOPE');
            }
            if ($isRead && ($rest === 'columns/tree' || $rest === 'columns/visible-tree')) {
                return $this->tree($companyId, $systemId, $scope);
            }
            if ($isRead && preg_match('#^columns/(\d+)/publish/effective-access$#', $rest, $cm) === 1) {
                $answer = $scope->effectiveAccess($systemId, (int) $cm[1]);

                return $answer === null
                    ? self::deny('该栏目不在委托范围内', 403, 'DELEGATE_OUT_OF_SCOPE')
                    : response()->json($answer);
            }
            if ($isRead && preg_match('#^columns/(\d+)(/|$)#', $rest, $cm) === 1 && $scope->ops($systemId, (int) $cm[1]) === []) {
                return self::deny('该栏目不在委托范围内', 403, 'DELEGATE_OUT_OF_SCOPE');
            }
            if ($isRead && $rest === 'columns') {
                $response = $next($request);
                if ($response instanceof JsonResponse && $response->getStatusCode() === 200) {
                    $data = $response->getData(true);
                    if (is_array($data) && array_is_list($data)) {
                        $keep = array_flip($scope->columnIds($systemId));
                        $response->setData(array_values(array_filter($data, static fn ($row): bool => is_array($row)
                            && (($row['node_type'] ?? '') === 'group' || isset($keep[(int) ($row['id'] ?? 0)])))));
                    }
                }

                return $response;
            }
        }

        return $next($request);
    }

    private function tree(int $companyId, int $systemId, DelegateScope $scope): Response
    {
        try {
            app(TenantMysqlMigrationService::class)->ensureSchema($companyId);

            return response()->json(app(SystemColumnService::class)->treeKeepingColumnIds($systemId, $scope->columnIds($systemId)));
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.tree_failed', ['company_id' => $companyId, 'system_id' => $systemId, 'error' => $e->getMessage()]);

            return self::deny('栏目树暂时无法读取', 503, 'UPSTREAM_UNAVAILABLE');
        }
    }

    private static function deny(string $message, int $status, string $code): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
