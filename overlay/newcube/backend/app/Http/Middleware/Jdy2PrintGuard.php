<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\PrintEngineController;
use App\Services\SystemApps\DesignableSystemAuthorizer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 审计修复 Z-040（overlay 新增文件，由 Jdy2DataPlaneGuardServiceProvider 挂到 api 组，排在鉴权之后）。
 *
 * 上游 PrintEngineController 把 /api/v1/print-templates/* 原样透传，X-System-Id 取自客户端请求头，
 * 不校验这个人是不是该应用的成员：企业里任何成员都能新建、修改、删除任意应用的打印模板，
 * 导出时还能顺带按 id 查出同企业成员和部门的名字。
 *
 *   写（新建 / 修改 / 删除 / 设默认）：要求有表单设计器维护权限，并且对该应用有搭建权限（与审批流、表单设计器同一个判定）。
 *   读（列表 / 详情 / 导出）：要求对模板所在栏目有读权限（company-service 的 publish/effective-access），或有搭建权限。
 *
 * 预置模板（print-template-presets）是全平台只读数据，不在这里管。
 */
class Jdy2PrintGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $action = (string) ($request->route()?->getActionName() ?? '');
        if ($action === PrintEngineController::class.'@presets') {
            // 预置模板只有「列表 / 按 id 取」两种只读形态（R1-12）；其它方法和路径形态不往下游送
            $presetPath = trim((string) $request->route('path'), '/');
            if (! in_array(strtoupper($request->getRealMethod()), ['GET', 'HEAD'], true)
                || ($presetPath !== '' && preg_match('#^\d+$#', $presetPath) !== 1)) {
                return response()->json(['message' => 'Not Found'], 404);
            }

            return $next($request);
        }
        if ($action !== PrintEngineController::class.'@templates') {
            return $next($request);
        }

        $path = trim((string) $request->route('path'), '/');
        // 正常路径只有「空 / {id} / {id}/default|export|export-batch」；其它形态（含多编一层的 %XX、..）不往下游送
        if ($path !== '' && preg_match('#^\d+(/(default|export|export-batch))?$#', $path) !== 1) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            // 这条路由在登录组里；没有身份只可能是本守卫排到了鉴权前面。宁可拒绝也不放行。
            Log::error('jdy2.print_guard.no_identity', ['path' => $path]);

            return response()->json(['message' => '缺少登录信息'], 401);
        }

        $systemId = (int) $request->headers->get('X-System-Id', 0);
        if ($systemId <= 0) {
            // 没有应用标识的请求 print-service 自己会 422，这里不重复判断
            return $next($request);
        }

        // R1-02：只有「GET / HEAD」和「POST {id}/export、POST {id}/export-batch」算读，其余一律按写处理。
        // 原来是列举写方法，POST {id} 这种下游没有的组合落进了「读」；而请求体 / 查询串里的 _method 会被原样转发，
        // 下游据此把它当成 DELETE / PUT 执行。带方法覆盖（_method 参数或 X-HTTP-Method-Override 头）的请求
        // 网关和下游对「这是什么方法」看法可能不一致，这里一律按写处理（A 包的全局中间件会直接 400，这里是第二道）。
        $method = strtoupper($request->getRealMethod());
        $hasOverride = $request->headers->has('X-HTTP-Method-Override')
            || $request->query->has('_method')
            || $request->request->has('_method')
            || ($request->isJson() && $request->json()->has('_method'));
        $isExport = $method === 'POST' && preg_match('#^\d+/(export|export-batch)$#', $path) === 1;
        $isRead = ! $hasOverride && (in_array($method, ['GET', 'HEAD'], true) || $isExport);
        $isWrite = ! $isRead;
        $mode = (string) config($isWrite ? 'jdy2_dataplane.print_write_guard' : 'jdy2_dataplane.print_read_guard', 'enforce');
        if ($mode === 'off') {
            return $next($request);
        }

        if ($isWrite) {
            // 和审批流同一个口径：除了系统在可搭建范围里，还要有「表单设计器维护/发布」权限
            $maintain = fn (): bool => Jdy2FormsGuardSupport::hasDesignerMaintain($request);
            if (! $this->remember('maintain:'.$companyId.':'.$userId, $maintain)) {
                return $this->deny($mode, $request, $next, $companyId, $userId, $systemId, $path, '没有表单设计器维护权限');
            }
            if (! $this->canDesign($companyId, $userId, $systemId)) {
                return $this->deny($mode, $request, $next, $companyId, $userId, $systemId, $path, '没有该应用的打印模板维护权限');
            }

            return $next($request);
        }

        // 读：先确定栏目。列表在查询参数里；按 id 的要问 print-service 这个模板挂在哪个栏目下。
        $columnId = $path === ''
            ? (int) $request->query('column_id', 0)
            : $this->templateColumnId($request, $companyId, $userId, $systemId, (int) strtok($path, '/'));
        if ($columnId <= 0) {
            // 列表缺 column_id（下游 422）或模板不存在（下游 404），交给下游按原样回
            return $next($request);
        }

        if (! $this->canReadColumn($companyId, $userId, $systemId, $columnId) && ! $this->canDesign($companyId, $userId, $systemId)) {
            return $this->deny($mode, $request, $next, $companyId, $userId, $systemId, $path, '没有该栏目的查看权限');
        }

        return $next($request);
    }

    private function deny(string $mode, Request $request, Closure $next, int $companyId, int $userId, int $systemId, string $path, string $message): Response
    {
        Log::warning('jdy2.print_guard.denied', [
            'company_id' => $companyId,
            'user_id' => $userId,
            'system_id' => $systemId,
            'method' => $request->method(),
            'path' => $path,
            'mode' => $mode,
        ]);

        return $mode === 'enforce' ? response()->json(['message' => $message], 403) : $next($request);
    }

    /** 搭建权限：结果缓存 30 秒（批量打印、设计器保存会连发请求）。校验服务不可用时按无权限处理。 */
    private function canDesign(int $companyId, int $userId, int $systemId): bool
    {
        return $this->remember('design:'.$companyId.':'.$userId.':'.$systemId, function () use ($companyId, $userId, $systemId): bool {
            return app(DesignableSystemAuthorizer::class)->authorize($companyId, $userId, $systemId) === null;
        });
    }

    private function canReadColumn(int $companyId, int $userId, int $systemId, int $columnId): bool
    {
        return $this->remember('read:'.$companyId.':'.$userId.':'.$systemId.':'.$columnId, function () use ($companyId, $userId, $systemId, $columnId): bool {
            $r = Http::timeout((int) config('atomic.company_timeout', 15))
                ->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/publish/effective-access');

            return $r->successful() && ! empty($r->json('can_read'));
        });
    }

    /** 模板所在栏目；模板不存在或取不到返回 0。只缓存查到的结果（模板不会换栏目）。 */
    private function templateColumnId(Request $request, int $companyId, int $userId, int $systemId, int $templateId): int
    {
        if ($templateId <= 0) {
            return 0;
        }
        $cacheKey = 'jdy2:print-col:'.$companyId.':'.$systemId.':'.$templateId;
        try {
            $cached = (int) Cache::get($cacheKey, 0);
            if ($cached > 0) {
                return $cached;
            }
            $r = Http::timeout(30)
                ->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                    'X-System-Id' => (string) $systemId,
                ])
                ->get(rtrim((string) config('atomic.print_url'), '/').'/api/v1/print-templates/'.$templateId);
            $columnId = $r->successful() ? (int) ($r->json('template.column_id') ?? 0) : 0;
            if ($columnId > 0) {
                Cache::put($cacheKey, $columnId, 600);
            }

            return $columnId;
        } catch (\Throwable $e) {
            Log::warning('jdy2.print_guard.template_lookup_failed', ['template_id' => $templateId, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    private function remember(string $key, Closure $resolver): bool
    {
        $cacheKey = 'jdy2:print-acl:'.$key;
        try {
            $cached = Cache::get($cacheKey);
            if ($cached === 1 || $cached === 0) {
                return $cached === 1;
            }
            $ok = (bool) $resolver();
            Cache::put($cacheKey, $ok ? 1 : 0, $ok ? 30 : 10);

            return $ok;
        } catch (\Throwable $e) {
            Log::warning('jdy2.print_guard.acl_lookup_failed', ['key' => $key, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
