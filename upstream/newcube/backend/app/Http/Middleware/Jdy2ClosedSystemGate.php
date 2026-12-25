<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\ClosedSystems;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\SystemTargetResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §4.1）：请求落在已关闭 / 已删除的系统上，读写都不给，409。
 *
 * 顺带把安装服务内部用的头剥掉：企业服务靠它们认「卸载时可以动已关闭的系统」，外面的人填了一律不算（product/60 §7b）。
 *
 * 企业一个关闭的系统都没有时，直接放行，不去认系统。认不出系统的放行：表单、审批服务自己还会挡写入。
 * 放行：系统列表、看一个系统的名字，关闭影响、关闭、恢复、删除（它们自己核对权限和状态）；「我的待办」这类跨系统列表由审批服务去掉已关闭的。
 */
class Jdy2ClosedSystemGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->remove('X-Jdy2-Undo-Systems');
        $request->headers->remove('X-Installer-Undo-Token');
        if (strtolower(trim((string) $request->headers->get('X-Service-Name', ''))) === 'installer-service') {
            $request->headers->remove('X-Service-Name');
        }
        $companyId = GatewayIdentity::companyId($request);
        $path = GatewayIdentity::apiPath($request);
        if ($companyId <= 0 || $path === null || $path === '' || $request->isMethod('OPTIONS')) {
            return $next($request);
        }
        $method = strtoupper($request->getRealMethod());
        if (! self::covers($method, $path)) {
            return $next($request);
        }
        $shut = ClosedSystems::of($companyId);
        if ($shut === []) {
            return $next($request);
        }
        foreach (self::targets($request, $method, $path) as $id) {
            if (isset($shut[$id])) {
                return $shut[$id] === 'gone'
                    ? response()->json(['code' => 'SYSTEM_DELETED', 'message' => '该系统已删除', 'data' => ['system_id' => $id]], 409)
                    : response()->json(['code' => 'SYSTEM_CLOSED', 'message' => '该系统已关闭，请联系管理员恢复后再使用', 'data' => ['system_id' => $id]], 409);
            }
        }

        return $next($request);
    }

    private static function covers(string $method, string $path): bool
    {
        if (preg_match('#^system-apps/\d+$#', $path) === 1) {
            return ! in_array($method, ['GET', 'HEAD', 'DELETE'], true); // 直接删由控制器回「请先关闭」
        }

        return preg_match('#^system-apps/\d+/(?!(close|reopen|destroy|close-impact)$)#', $path) === 1
            || preg_match('#^(forms/instances|forms/designer|approval-runtime|approval-flows|print-templates|data-factory|docgen|columns)(/|$)#', $path) === 1;
    }

    /** @return list<int> */
    private static function targets(Request $request, string $method, string $path): array
    {
        if (preg_match('#^system-apps/(\d+)(/|$)#', $path, $m) === 1) {
            return [(int) $m[1]];
        }
        $given = (int) $request->input('system_id', 0) ?: (int) $request->headers->get('X-System-Id', 0);
        $write = ! in_array($method, ['GET', 'HEAD'], true);
        $id = match (true) {
            str_starts_with($path, 'forms/instances') => SystemTargetResolver::formsInstanceTarget($request),
            // 数据流是企业级的：页面带的 app_id 不一定是来源系统，只拦「点名看这个系统的表单」；运行时来源关没关由数据工厂自己判
            str_starts_with($path, 'data-factory') => preg_match('#^data-factory/cube/#', $path) === 1 ? SystemTargetResolver::dataFactoryTarget($request) : 0,
            str_starts_with($path, 'docgen') => 0,
            // 待办、已办可以跨系统查：页面顺手带的 X-System-Id 不算点名这个系统
            str_starts_with($path, 'approval-runtime') => (int) $request->input('system_id', 0),
            default => $given,
        };
        if ($write && str_starts_with($path, 'docgen/')) {
            $sub = substr($path, 7);
            // 规则可以停用、删除、改；只拦会真的去写单据的
            return preg_match('#^(preview|run|jobs/|links/follow)#', $sub) === 1 || preg_match('#^rules/\d+/enable$#', $sub) === 1
                ? SystemTargetResolver::docgenTargets($request, $method, $path) ?? [] : [];
        }

        return $id > 0 ? [$id] : [];
    }
}
