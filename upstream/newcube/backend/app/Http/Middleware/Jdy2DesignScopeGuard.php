<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2LogSpool;
use App\Support\Jdy2\SystemTargetResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（P4 系统搭建权限）：改系统结构的写接口，统一核对「这个系统在不在我的可搭建范围里」。
 *
 * 上游保存表单、新建 / 改名 / 移动 / 删除 / 恢复栏目，只核对「有没有设计器维护权限」，系统改名和删除连这个也不核对；
 * 读设计时却是核对范围的。只许搭 A 系统的管理员知道编号就能改本企业的 B 系统。
 *
 * 新建系统（POST system-apps）：上游只核对套餐的系统数，普通员工直接调接口也能建。这里要求「表单设计器维护/发布」权限
 * （perm_key formDesignerMaintain，就是「CUBE系统设置」菜单用的那一项；超管天然有）。系统改名 / 删除同样要这个权限。
 *
 * 新建成功后，如果他的可搭建范围是「设置系统」，把这个新系统加进去（编号只取自刚建成功的返回），并记审计。
 * 不加的话他建完在列表里看不到、也发布不了。加不进去不影响系统已经建好，记一条失败的审计。
 *
 * 放行：系统在 company-service 的 designable 列表里（超管是全部系统），或者这个系统是他自己建的。
 * 自己建的也要**现在**还有维护权限才能改名、删除：原来的管理员降为普通员工以后不再放行（XC 第 4 条）。
 * 原来的维护权限检查照旧在后面执行，这里只多一道，不替代。
 * 不管（实测已经拦住）：看板、聚合页、发布权限由 company-service 自己核对范围；审批流有 Jdy2ApprovalFlowGuard，
 * 打印模板有 Jdy2PrintGuard；访问成员看的是「系统管理」权限。
 * 旧式 /columns/{id} 不带系统编号，前端已不用，只留给超管。
 *
 * AI 发布、应用安装、沙箱合并直接调 company / forms，不经过网关，不受影响。
 */
class Jdy2DesignScopeGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $closing = preg_match('#^system-apps/(\d+)/(close|reopen|destroy|close-impact)$#', (string) GatewayIdentity::apiPath($request), $m) === 1 ? (int) $m[1] : 0; // jdy2-close: impact read
        if (config('atomic.mode') !== 'remote' || ($request->isMethodSafe() && $closing === 0)) {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $path = GatewayIdentity::apiPath($request);
        if ($companyId <= 0 || $userId <= 0 || $path === null || ! ($closing > 0 || self::covers($path))) { // jdy2-close: covers
            return $next($request);
        }

        if ($path === 'system-apps') {
            $denied = $this->requireMaintain($companyId, $userId, $path, '您没有新建系统的权限。只有企业超级管理员，或在「管理员权限配置」里勾选了「表单设计器维护/发布」的管理员可以新建，请联系企业超级管理员');
            if ($denied !== null) {
                return $denied;
            }
            $response = $next($request);
            if ($response->getStatusCode() === 201 && $response instanceof JsonResponse) {
                $this->claimScope($request, $companyId, $userId, (int) ($response->getData(true)['id'] ?? 0));
            }

            return $response;
        }

        if (str_starts_with($path, 'columns/')) {
            return GatewayIdentity::isSuperAdmin($companyId, $userId)
                ? $next($request)
                : $this->deny($companyId, $userId, 0, $path);
        }

        $systemId = $closing ?: SystemTargetResolver::designTarget($request, strtoupper($request->getRealMethod()), $path); // jdy2-close: target
        if ($systemId === null || $systemId <= 0) {
            return $next($request); // 缺 system_id 由控制器回 422
        }
        $allowed = Jdy2FormsGuardSupport::canDesignApp($request, $systemId, $closing > 0); // jdy2-close: any state
        if ($allowed instanceof JsonResponse) {
            return $allowed;
        }
        if (! $allowed && ! $this->isCreator($companyId, $userId, $systemId)) {
            return $this->deny($companyId, $userId, $systemId, $path);
        }
        // 栏目、表单这些接口后面还会核对维护权限；系统改名和删除后面没有人核对，在这里补
        if ($closing > 0 || preg_match('#^system-apps/\d+$#', $path) === 1) { // jdy2-close: maintain
            $denied = $this->requireMaintain($companyId, $userId, $path, '您没有修改或删除系统的权限，请联系企业超级管理员');

            return $denied ?? $next($request);
        }

        return $next($request);
    }

    private function claimScope(Request $request, int $companyId, int $userId, int $systemId): void
    {
        if ($systemId <= 0) {
            return;
        }
        try {
            $r = Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->post(rtrim((string) config('atomic.company_url'), '/').'/api/v1/internal/jdy2/system-apps/'.$systemId.'/claim-build-scope');
            if ($r->successful() && $r->json('granted') !== true) {
                return; // 超管、「全部系统」：不用加
            }
            $ok = $r->successful();
            $groupId = $r->json('group_id');
        } catch (\Throwable) {
            $ok = false;
            $groupId = null;
        }
        if (! $ok) {
            Log::warning('jdy2.design_scope.claim_failed', ['company_id' => $companyId, 'user_id' => $userId, 'system_id' => $systemId]);
        }
        Jdy2LogSpool::record('audit', [
            'module' => 'system',
            'action' => 'system.scope_auto_add',
            'result' => $ok ? 'success' : 'fail',
            'side' => 'tenant',
            'level' => 2,
            'company_id' => $companyId,
            'actor_user_id' => $userId,
            'actor_company_id' => $companyId,
            'target_type' => 'system_app',
            'target_id' => (string) $systemId,
            'method' => $request->getMethod(),
            'route' => '/'.ltrim($request->path(), '/'),
            'status' => 201,
            'diff' => ['op' => 'add_to_build_scope', 'system_id' => $systemId, 'group_id' => $groupId],
        ]);
    }

    private static function covers(string $path): bool
    {
        return $path === 'system-apps'
            || $path === 'forms/designer/definitions'
            || preg_match('#^columns/\d+(/|$)#', $path) === 1
            || preg_match('#^system-apps/\d+(/columns(/\d+(/(name|move|restore))?)?)?$#', $path) === 1;
    }

    private function isCreator(int $companyId, int $userId, int $systemId): bool
    {
        try {
            $r = Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$systemId);
        } catch (\Throwable) {
            return false;
        }

        return $r->successful() && (int) $r->json('created_by_user_id') === $userId;
    }

    /** null = 有维护权限；明确没有回 403；问不到回 502（不能让「查不到」看起来像「没权限」） */
    private function requireMaintain(int $companyId, int $userId, string $path, string $message): ?JsonResponse
    {
        try {
            $r = Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/form-designer/maintain-access');
        } catch (\Throwable) {
            $r = null;
        }
        if ($r === null || ! $r->successful()) {
            return response()->json(['message' => '无法校验系统搭建权限，请稍后重试'], 502);
        }
        if ((string) $r->json('access') === 'edit') {
            return null;
        }
        Log::warning('jdy2.design_scope.maintain_denied', ['company_id' => $companyId, 'user_id' => $userId, 'path' => $path]);

        return Jdy2FormsGuardSupport::forbidden($message);
    }

    private function deny(int $companyId, int $userId, int $systemId, string $path): JsonResponse
    {
        Log::warning('jdy2.design_scope.denied', ['company_id' => $companyId, 'user_id' => $userId, 'system_id' => $systemId, 'path' => $path]);

        return Jdy2FormsGuardSupport::forbidden('该应用不在表单设计器可用范围内');
    }
}
