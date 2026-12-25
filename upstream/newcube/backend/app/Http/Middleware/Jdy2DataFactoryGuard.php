<?php

namespace App\Http\Middleware;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Api\V1\DataFactoryEngineController;
use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 审计修复 Z-019 / Z-041 / Z-154（overlay 新增文件，由 Jdy2DataPlaneGuardServiceProvider 挂到 api 组，排在鉴权之后）。
 *
 * 上游 DataFactoryEngineController::proxy 把 /api/v1/data-factory/* 原样透传，只挡了字面的 /internal/ 前缀：
 *   - 企业里任何成员都能建数据集、发布数据流，把本企业所有表单的数据物化出来读走（Z-019）；
 *   - 路由参数只解码一次，再编码一层的 internal 能绕过那个前缀判断（Z-041）；
 *   - 探针、数据源调试接口也跟着对所有登录用户开放（Z-154）。
 *
 * 只管 proxy 这一个动作；定时回调 scheduledRun 走自己的口令校验，不经过这里。
 */
class Jdy2DataFactoryGuard
{
    /** 本次请求的可搭建范围；Jdy2DataPlaneGuardServiceProvider 发往 datafactory-service 时变成 X-Jdy2-Design-Scope 头 */
    public const SCOPE_ATTR = 'jdy2_df_scope';

    /** 只用于联调的接口：探针会在租户库建表写数，数据源 test 返回完整模型 */
    private const DEBUG_PATHS = ['tenant/self-crud-probe', 'data-sources/test'];

    public function handle(Request $request, Closure $next): Response
    {
        $action = (string) ($request->route()?->getActionName() ?? '');
        if ($action !== DataFactoryEngineController::class.'@proxy') {
            return $next($request);
        }

        // 1) 路径形态。路由参数已经被框架解码过一次（中文表名这类正常的编码到这里已是原文），
        //    解码后还留着 %XX 就是多编了一层，下游再解一次会变成别的路径——直接拒绝；
        //    再循环解码几轮，看有没有 internal / .. 段。
        $rawPath = (string) $request->getPathInfo();
        $path = trim((string) $request->route('path'), '/');
        //    解码后带 ? 或 #（R1-03）：上游控制器把路径原样拼进下游地址，? 之后变成查询串，
        //    「tenant/self-crud-probe?」在这里对不上调试接口名单，到了下游却是 tenant/self-crud-probe。控制字符同理。
        if (preg_match('/%[0-9a-fA-F]{2}/', $path) === 1
            || preg_match('/[?#\x00-\x1F\x7F]/', $path) === 1
            || $this->looksLikeInternal($path)) {
            Log::warning('jdy2.datafactory_guard.path_rejected', [
                'company_id' => (int) $request->attributes->get('company_id', 0),
                'user_id' => (int) $request->attributes->get('user_id', 0),
                'path' => mb_substr($rawPath, 0, 200),
            ]);

            return $this->notFound();
        }

        $normalized = strtolower($path);
        if (in_array($normalized, self::DEBUG_PATHS, true)) {
            return $this->notFound();
        }

        // 2) 身份
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            // 这条路由在登录组里；没有身份只可能是本守卫排到了鉴权前面。宁可拒绝也不放行。
            Log::error('jdy2.datafactory_guard.no_identity', ['path' => $path]);

            return response()->json(['message' => '缺少登录信息'], 401);
        }

        // 3) 菜单权限
        $mode = (string) config('jdy2_dataplane.datafactory_menu_guard', 'enforce');
        if ($this->isMemberReadable($request, $normalized)) {
            return $next($request);
        }

        if ($mode !== 'off' && ! $this->hasDataFactoryMenu($companyId, $userId)) {
            Log::warning('jdy2.datafactory_guard.menu_denied', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'method' => $request->method(),
                'path' => $path,
                'mode' => $mode,
            ]);
            if ($mode === 'enforce') {
                return response()->json(['message' => '没有数据工厂的操作权限'], 403);
            }
        }

        // 4) 可搭建范围（XL，RG-2）：在这里算，带给 datafactory-service 去核对（流、数据源属于哪个系统只有它知道）
        if (config('jdy2_dataplane.datafactory_scope_guard', 'enforce') !== 'off') {
            $scope = $this->designScope($request, $companyId, $userId);
            if ($scope instanceof JsonResponse) {
                return $scope;
            }
            $request->attributes->set(self::SCOPE_ATTR, $scope);
            // 开关 MANAGE_NEED_MAINTAIN（缺省关）：改动和运行还要表单设计器的维护权限，和设计器保存一致（XL / R18 扫描）
            if ($scope !== 'all' && (bool) config('jdy2_dataplane.manage_need_maintain', false) && $this->isChange($request, $normalized) && ! $this->hasMaintain($request, $companyId, $userId)) {
                Log::warning('jdy2.datafactory_guard.maintain_denied', ['company_id' => $companyId, 'user_id' => $userId, 'method' => $request->method(), 'path' => $path]);

                return response()->json(['message' => '没有维护权限，不能修改或运行数据工厂'], 403);
            }
        }

        return $next($request);
    }

    /** all = 企业超管；否则是系统编号清单。缓存 15 秒：设计器一个页面会连发十几个请求 */
    private function designScope(Request $request, int $companyId, int $userId): string|JsonResponse
    {
        $key = 'jdy2:df-scope:'.$companyId.':'.$userId;
        try {
            $cached = Cache::get($key);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        } catch (\Throwable) {
            // 缓存不可用就直接问
        }
        if (GatewayIdentity::isSuperAdmin($companyId, $userId)) {
            $scope = 'all';
        } else {
            $ids = Jdy2FormsGuardSupport::designableAppIds($request);
            if ($ids instanceof JsonResponse) {
                return $ids;
            }
            $scope = $ids === [] ? '0' : implode(',', $ids);
        }
        try {
            Cache::put($key, $scope, 15);
        } catch (\Throwable) {
        }

        return $scope;
    }

    /** 除了读和「预览表单数据」以外都算改动：保存、改名、发布、复制、草稿、定时、运行、重跑、删除、导入、连接、建数据集 */
    private function isChange(Request $request, string $path): bool
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return false;
        }

        return preg_match('#^cube/menus/\d+/preview$#', $path) !== 1;
    }

    private function hasMaintain(Request $request, int $companyId, int $userId): bool
    {
        $key = 'jdy2:df-maintain:'.$companyId.':'.$userId;
        try {
            $cached = Cache::get($key);
            if ($cached === 1 || $cached === 0) {
                return $cached === 1;
            }
        } catch (\Throwable) {
        }
        $ok = Jdy2FormsGuardSupport::hasDesignerMaintain($request);
        try {
            Cache::put($key, $ok ? 1 : 0, 15);
        } catch (\Throwable) {
        }

        return $ok;
    }

    /**
     * 聚合页要列出已发布的数据流、读输出表数据。第二轮（R1-04）起这两个只读接口缺省也要菜单：
     * 输出表是按全企业数据算出来的，不经过栏目数据权限，豁免等于任何成员都能读全部数据流的输出。
     * DATAFACTORY_MEMBER_READ_EXEMPT=true 时恢复豁免（没有数据工厂菜单的成员也能看聚合页）。
     */
    private function isMemberReadable(Request $request, string $path): bool
    {
        if (! (bool) config('jdy2_dataplane.datafactory_member_read_exempt', false) || ! $request->isMethod('GET')) {
            return false;
        }

        return $path === 'flows' || preg_match('#^flows/\d+/output-data$#', $path) === 1;
    }

    private function looksLikeInternal(string $path): bool
    {
        $current = $path;
        for ($i = 0; $i < 4; $i++) {
            $lower = strtolower(str_replace('\\', '/', $current));
            $segments = explode('/', trim($lower, '/'));
            // internal 只看第一段（下游的内部路由都在 /internal/ 下）；表名恰好叫 internal 的不受影响
            if (($segments[0] ?? '') === 'internal' || in_array('..', $segments, true) || in_array('.', $segments, true)) {
                return true;
            }
            if (str_contains($current, "\0")) {
                return true;
            }
            $decoded = rawurldecode($current);
            if ($decoded === $current) {
                return false;
            }
            $current = $decoded;
        }

        // 解了四轮还在变：不是正常请求
        return true;
    }

    /**
     * 「数据工厂」菜单是否对这个人可见：与侧栏同一套判定（平台模板 ∩ 企业启用 ∩ 身份权限），
     * 超管全量、管理员看 perm_key、员工看菜单授权。结果缓存 60 秒，数据工厂设计器一个页面会连发十几个请求。
     * 取不到身份（company-service 不可用）时菜单里不会有这一项，等于拒绝。
     */
    private function hasDataFactoryMenu(int $companyId, int $userId): bool
    {
        $routeKey = (string) config('jdy2_dataplane.datafactory_menu_route_key', 'basic-settings_data-factory');
        $cacheKey = 'jdy2:df-menu:'.$companyId.':'.$userId.':'.md5($routeKey);

        try {
            $cached = Cache::get($cacheKey);
            if ($cached === 1 || $cached === 0) {
                return $cached === 1;
            }
            $tree = app(MenuAssemblyService::class)->assembleForCompany($companyId, $userId);
            $has = $this->treeHasRouteKey($tree, $routeKey);
            // 「没有」只缓存 10 秒：刚被授权的人不用等一分钟
            Cache::put($cacheKey, $has ? 1 : 0, $has ? 60 : 10);

            return $has;
        } catch (\Throwable $e) {
            Log::warning('jdy2.datafactory_guard.menu_lookup_failed', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param  array<int, mixed>  $nodes
     */
    private function treeHasRouteKey(array $nodes, string $routeKey): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if ((string) ($node['routeKey'] ?? $node['route_key'] ?? '') === $routeKey) {
                return true;
            }
            if (isset($node['children']) && is_array($node['children']) && $this->treeHasRouteKey($node['children'], $routeKey)) {
                return true;
            }
        }

        return false;
    }

    private function notFound(): Response
    {
        return response('{"message":"Not Found"}', 404)->header('Content-Type', 'application/json');
    }
}
