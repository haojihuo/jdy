<?php

namespace App\Http\Middleware;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * jdy2 overlay 新增文件（审计修复 2026-12，C 包）：网关侧表单 / 审批守卫共用的几个查询。
 * 不是中间件，只是和它们放在一起（Jdy2FormsInstanceScope、Jdy2FormsDesignerSourceGuard、Jdy2ApprovalFlowGuard、Jdy2ApprovalStartGuard）。
 */
class Jdy2FormsGuardSupport
{
    /** @return array{0: int, 1: int} 登录中间件写进来的企业号、用户号 */
    public static function context(Request $request): array
    {
        return [
            (int) $request->attributes->get('company_id', 0),
            (int) $request->attributes->get('user_id', 0),
        ];
    }

    /**
     * 调 forms-service 内部入口用的头：企业号、用户号来自登录状态，不取请求里的任何东西。
     *
     * @return array<string, string>
     */
    public static function formsHeaders(Request $request, int $systemId = 0): array
    {
        [$companyId, $userId] = self::context($request);
        $headers = [
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ];
        // 应用隔离模式下 forms-service 用 X-System-Id 定位应用表；和 FormsEngineController::formsClient 同一个口径
        $systemId = $systemId > 0 ? $systemId : (int) $request->headers->get('X-System-Id', 0);
        if ($systemId > 0) {
            $headers['X-System-Id'] = (string) $systemId;
        }
        // 服务间口令不在这里加：A 包的 Jdy2GatewayGuardServiceProvider 会给所有发往 forms-service 的请求统一带上

        return $headers;
    }

    /**
     * 这张表单定义真正属于哪个应用、哪个栏目（问 forms-service，不信请求里带的）。
     * 定义一旦建出来，归属就不会变，所以查到的结果缓存一天；查不到不缓存。
     *
     * @return array{system_id: int, column_id: int}|JsonResponse
     */
    public static function definitionScope(Request $request, int $definitionId): array|JsonResponse
    {
        [$companyId] = self::context($request);
        $headerSystemId = (int) $request->headers->get('X-System-Id', 0);
        $cacheKey = 'jdy2:formdef-scope:'.$companyId.':'.$headerSystemId.':'.$definitionId;

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && (int) ($cached['system_id'] ?? 0) > 0 && (int) ($cached['column_id'] ?? 0) > 0) {
                return ['system_id' => (int) $cached['system_id'], 'column_id' => (int) $cached['column_id']];
            }
        } catch (\Throwable) {
            // 缓存不可用就直接问
        }

        try {
            $r = Http::timeout(10)->acceptJson()
                ->withHeaders(self::formsHeaders($request))
                ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/internal/jdy2/forms/definition-scope', [
                    'definition_id' => $definitionId,
                ]);
        } catch (\Throwable) {
            return response()->json(['message' => '无法核对表单归属，请稍后重试'], 502);
        }

        // 路由不存在（forms-service 那一侧的 overlay 没叠上）时 Laravel 也回 404，但没有 message=definition_id not found
        if ($r->status() === 404 && (string) $r->json('message') === 'definition_id not found') {
            return response()->json(['message' => 'definition_id not found'], 422);
        }
        $systemId = (int) $r->json('system_id');
        $columnId = (int) $r->json('column_id');
        if (! $r->successful() || $systemId <= 0 || $columnId <= 0) {
            // 核对不了就拒绝，不放行：放行等于回到「不带栏目就不设限」
            return response()->json([
                'message' => '无法核对表单归属，请稍后重试',
                'upstream_status' => $r->status(),
            ], 502);
        }

        $scope = ['system_id' => $systemId, 'column_id' => $columnId];
        try {
            Cache::put($cacheKey, $scope, 86400);
        } catch (\Throwable) {
            // 缓存写不进去不影响本次请求
        }

        return $scope;
    }

    /**
     * 当前用户对这个应用有没有访问权：在「可访问的应用」或「可搭建的应用」里就算有。
     * 两个列表都来自 company-service（超管看得到全部）。同一个请求里只问一次。
     *
     * @return bool|JsonResponse  company-service 问不到时返回 502，不放行
     */
    public static function canAccessApp(Request $request, int $systemId): bool|JsonResponse
    {
        if ($systemId <= 0) {
            return false;
        }

        foreach (['accessible', 'designable'] as $kind) {
            $ids = self::appIds($request, $kind);
            if ($ids instanceof JsonResponse) {
                return $ids;
            }
            if (in_array($systemId, $ids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 当前用户能进入的全部应用：可访问的加上可搭建的。
     *
     * @return list<int>|JsonResponse
     */
    public static function enterableAppIds(Request $request): array|JsonResponse
    {
        $all = [];
        foreach (['accessible', 'designable'] as $kind) {
            $ids = self::appIds($request, $kind);
            if ($ids instanceof JsonResponse) {
                return $ids;
            }
            $all = array_merge($all, $ids);
        }

        return array_values(array_unique($all));
    }

    /** 当前用户能不能搭建这个应用（表单设计器的 build_scope） */
    public static function canDesignApp(Request $request, int $systemId, bool $withClosed = false): bool|JsonResponse
    {
        if ($systemId <= 0) {
            return false;
        }
        $ids = self::appIds($request, $withClosed ? 'designable?state=all' : 'designable'); // jdy2-close: with closed

        return $ids instanceof JsonResponse ? $ids : in_array($systemId, $ids, true);
    }

    /** @return list<int>|JsonResponse 当前用户能搭建的应用；问不到时返回 502 */
    public static function designableAppIds(Request $request): array|JsonResponse
    {
        return self::appIds($request, 'designable');
    }

    /** @return list<int> 当前用户能搭建的应用；问不到时当作没有 */
    public static function designableIds(Request $request): array
    {
        $ids = self::appIds($request, 'designable');

        return is_array($ids) ? $ids : [];
    }

    /** 当前用户有没有表单设计器的维护权限（和 FormsEngineController::denyUnlessFormDesignerMaintain 同一个接口） */
    public static function hasDesignerMaintain(Request $request): bool
    {
        [$companyId, $userId] = self::context($request);
        try {
            $r = Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/form-designer/maintain-access');
        } catch (\Throwable) {
            return false;
        }

        return $r->successful() && (string) ($r->json('access') ?? '') === 'edit';
    }

    public static function forbidden(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 403);
    }

    /**
     * @return list<int>|JsonResponse
     */
    private static function appIds(Request $request, string $kind): array|JsonResponse
    {
        $memoKey = 'jdy2_app_ids_'.$kind;
        $memo = $request->attributes->get($memoKey);
        if (is_array($memo)) {
            return $memo;
        }

        [$companyId, $userId] = self::context($request);
        try {
            $r = Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$kind);
        } catch (\Throwable) {
            return response()->json(['message' => '无法校验应用权限，请稍后重试'], 502);
        }
        if ($r->status() === 403) {
            // company-service 明确说没有任何此类权限
            $request->attributes->set($memoKey, []);

            return [];
        }
        if ($r->failed()) {
            return response()->json(['message' => '无法校验应用权限，请稍后重试', 'upstream_status' => $r->status()], 502);
        }

        $payload = $r->json();
        $items = [];
        if (is_array($payload)) {
            $items = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : (array_is_list($payload) ? $payload : []);
        }
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $id = (int) ($item['id'] ?? $item['system_app_id'] ?? $item['system_id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        $request->attributes->set($memoKey, $ids);

        return $ids;
    }
}
