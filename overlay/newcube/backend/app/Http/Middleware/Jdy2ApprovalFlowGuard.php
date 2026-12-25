<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-021）：审批流模板接口的权限检查。挂在 /api/v1/approval-flows* 的全部路由上。
 *
 * 原来网关只查有没有登录就原样转发，workflow-service 也只读企业号、用户号：
 * 企业内任何成员都能把任意流程表单的审批流改成自己审批、删节点、启用旧版本或删除模板。
 * 对比表单定义的保存，是要过「表单设计器维护权限 + 该应用在可搭建范围内」两道检查的。
 *
 * 现在：
 *   - 写接口（保存、新增版本、启用、删除）：要有表单设计器维护权限，并且该应用在调用者的可搭建范围内；
 *   - 读接口（版本列表、当前版本、版本详情）：能搭该应用的看全部；对这张表单有权限（可见 / 可填）
 *     或参与过它的审批的，只看到有没有流程、哪个版本，不给节点设置和人员编号；其余 403（见 read()）。
 *
 * 所有这些路由的 system_id 本来就是必填；缺了由控制器回 422。
 */
class Jdy2ApprovalFlowGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote') {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $systemId = (int) $request->input('system_id', 0);
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0) {
            return $next($request);
        }

        if ($request->isMethodSafe()) {
            $allowed = Jdy2FormsGuardSupport::canAccessApp($request, $systemId);
            if ($allowed instanceof JsonResponse) {
                return $allowed;
            }

            if (! $allowed) {
                return Jdy2FormsGuardSupport::forbidden('无权访问该应用');
            }

            return $this->read($request, $next, $companyId, $userId, $systemId); // jdy2-flowread: 按表单权限给
        }

        if (! Jdy2FormsGuardSupport::hasDesignerMaintain($request)) {
            return Jdy2FormsGuardSupport::forbidden('没有表单设计器维护权限');
        }
        $allowed = Jdy2FormsGuardSupport::canDesignApp($request, $systemId);
        if ($allowed instanceof JsonResponse) {
            return $allowed;
        }

        return $allowed ? $next($request) : Jdy2FormsGuardSupport::forbidden('该应用不在表单设计器可用范围内');
    }

    /**
     * jdy2-flowread：读流程设置。能搭这个系统的人照旧看全部；其余的人要对这张表单有权限（可见 / 可填），
     * 或者是这张表单审批的参与人，而且只给「有没有流程、哪个版本」，不给节点设置和人员编号。都不是就 403。
     */
    private function read(Request $request, Closure $next, int $companyId, int $userId, int $systemId): Response
    {
        // 路径用归一以后的，认不出的一律不给。不指望入口的 Jdy2RequestHygiene：它可以单独设成只记日志或关掉
        $path = GatewayIdentity::apiPath($request);
        if ($path === 'approval-flows/stuck') {
            return $next($request); // 卡住的审批：控制器自己核对维护权限和可搭建范围
        }
        if ($path === null || preg_match('#^approval-flows(?:/(current|[0-9]+))?$#D', $path, $m) !== 1) {
            return Jdy2FormsGuardSupport::forbidden('没有权限查看');
        }
        $design = Jdy2FormsGuardSupport::canDesignApp($request, $systemId);
        if ($design instanceof JsonResponse) {
            return $design;
        }
        $denied = fn (): JsonResponse => Jdy2FormsGuardSupport::forbidden('没有这张表单的权限，看不到它的流程');
        if ($design) {
            $response = $next($request);

            return self::sameSystem($response, $systemId) ? $response : $denied();
        }
        $allowed = fn (int $columnId): bool => $columnId > 0
            && app(Jdy2RuntimeDefinitionRead::class)->runtimeAccess($companyId, $userId, $systemId, $columnId) !== null;

        $byId = ctype_digit($m[1] ?? '');
        if (! $byId) {
            $columnId = (int) $request->input('column_id', 0);
            if ($columnId <= 0) {
                return $next($request); // 缺 column_id 由控制器回 422
            }
            if (! $allowed($columnId)) {
                return $denied();
            }
        }
        $response = $next($request);
        $body = $response instanceof JsonResponse ? $response->getData(true) : null;
        if ($byId && ($response->getStatusCode() === 404 || ($response->getStatusCode() === 200 && ! $allowed((int) ($body['column_id'] ?? 0))))) {
            return $denied(); // 没有和没权限回得一样，不能拿编号一个个试
        }
        if ($response->getStatusCode() !== 200) {
            return $response;
        }
        if (! is_array($body) || ! self::sameSystem($response, $systemId, $byId ? 0 : $columnId)) {
            return $denied();
        }
        if (is_array($body['items'] ?? null)) {
            $body = ['items' => array_map(fn ($v): array => self::brief(is_array($v) ? $v : []), array_values($body['items']))];
        } else {
            $body = self::brief($body) + ['id' => null, 'flow' => ['nodes' => []]];
        }

        return response()->json($body);
    }

    /** 回来的每一版都得是请求里说的那个系统（给了栏目的，也得是那个栏目），对不上就当没权限；还没配过流程的是空的，不算 */
    private static function sameSystem(Response $response, int $systemId, int $columnId = 0): bool
    {
        if ($response->getStatusCode() !== 200) {
            return true;
        }
        $body = $response instanceof JsonResponse ? $response->getData(true) : null;
        if (! is_array($body)) {
            return false;
        }
        foreach (is_array($body['items'] ?? null) ? $body['items'] : [$body] as $row) {
            if (! is_array($row) || (($row['id'] ?? null) !== null || ! empty($row['flow']['nodes']))
                && ((int) ($row['system_id'] ?? 0) !== $systemId || ($columnId > 0 && (int) ($row['column_id'] ?? 0) !== $columnId))) {
                return false;
            }
        }

        return true;
    }

    /** 只留不涉及节点和人员的几项 */
    private static function brief(array $version): array
    {
        return array_intersect_key($version, array_flip(['id', 'system_id', 'column_id', 'version', 'status', 'node_count', 'published_at', 'created_at', 'updated_at']));
    }
}
