<?php

namespace App\Support\Jdy2;

use App\Http\Middleware\Jdy2FormsGuardSupport;
use Illuminate\Http\Request;

/**
 * 「这个请求落在哪个系统上」的共享解析（overlay 新增文件，市场 MG 包；契约 product/15 MZ12、§6.1-4；M3 §5.2）。
 *
 * designTarget() 的逻辑从 Jdy2DelegationDesignLock::targetSystem 原样复制（委托设计锁文件归 W2，本包不改它；
 * 设计锁改为引用本类留给 W2 之后统一——写在 MG 交接单里）。两边规则要保持一致：上游加了新的设计写接口，两处一起加。
 *
 * 市场闸门另外要的几种（设计锁用不到）：
 *   - 表单实例：按 definition_id 问 forms-service 真实归属（与 Jdy2FormsInstanceScope 同一个查询、同一个缓存键，
 *     那个中间件挂在路由上、比 api 组里的闸门晚执行，所以这里自己查一次）；查不到退回请求里的 system_id。
 *   - 审批运行时：前端每个调用都带 system_id（工作流按系统定位实例表），用它；
 *   - 数据工厂：app_id 就是 system_id（study/14），请求体 / 查询串里取；
 *   - docgen：规则、作业、触发、回写等只给 id 的，问 docgen 的解析口（MarketClient::docgenSystems），来源和目标两个系统都算。
 *
 * 返回约定：null = 这个请求不归这一类；0 / [] = 是这一类但认不出系统（调用方按自己的策略处理：设计锁宁可多拦，市场闸门记日志放行）。
 */
final class SystemTargetResolver
{
    /**
     * 这次「结构写操作」改的是哪个系统（与 Jdy2DelegationDesignLock::targetSystem 相同）。
     *
     * @return int|null null = 不是设计写接口；0 = 是，但认不出系统
     */
    public static function designTarget(Request $request, string $method, string $path): ?int
    {
        if ($path === 'forms/designer/definitions' && $method === 'POST') {
            return max(0, (int) $request->input('system_id', 0));
        }
        if (preg_match('#^system-apps/(\d+)$#', $path, $m) === 1 && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
            return (int) $m[1];
        }
        if (preg_match('#^system-apps/(\d+)/columns(/\d+(/(name|move|restore))?)?$#', $path, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('#^system-apps/(\d+)/columns/\d+/(dashboard|aggregate)/definition$#', $path, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('#^system-apps/(\d+)/(columns/\d+/publish|access-members)$#', $path, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('#^columns/\d+(/(name|move|restore))?$#', $path) === 1) {
            return max(0, (int) $request->headers->get('X-System-Id', 0));
        }
        if ($path === 'approval-flows' || str_starts_with($path, 'approval-flows/')) {
            return max(0, (int) $request->input('system_id', 0));
        }
        if ($path === 'print-templates' || str_starts_with($path, 'print-templates/')) {
            if (preg_match('#/(export|export-batch)$#', $path) === 1) {
                return null;
            }

            return max(0, (int) $request->headers->get('X-System-Id', 0));
        }

        return null;
    }

    /** 表单实例接口（forms/instances*）的系统；0 = 认不出 */
    public static function formsInstanceTarget(Request $request): int
    {
        $definitionId = (int) $request->input('definition_id', 0);
        if ($definitionId > 0) {
            $scope = Jdy2FormsGuardSupport::definitionScope($request, $definitionId);
            if (is_array($scope) && (int) ($scope['system_id'] ?? 0) > 0) {
                return (int) $scope['system_id'];
            }
        }
        $sid = (int) $request->input('system_id', 0);

        return $sid > 0 ? $sid : max(0, (int) $request->headers->get('X-System-Id', 0));
    }

    /** 审批运行时（approval-runtime/*）的系统：前端每个调用都带 system_id；0 = 没带 */
    public static function approvalTarget(Request $request): int
    {
        $sid = (int) $request->input('system_id', 0);

        return $sid > 0 ? $sid : max(0, (int) $request->headers->get('X-System-Id', 0));
    }

    /** 打印（print-templates*）的系统：前端带 X-System-Id 头（同 Jdy2PrintGuard）；0 = 没带 */
    public static function printTarget(Request $request): int
    {
        $sid = (int) $request->headers->get('X-System-Id', 0);

        return $sid > 0 ? $sid : max(0, (int) $request->input('system_id', 0));
    }

    /** 数据工厂（data-factory/*）：app_id = system_id；0 = 没带 */
    public static function dataFactoryTarget(Request $request): int
    {
        foreach (['app_id', 'system_id'] as $k) {
            $v = $request->input($k);
            if (is_numeric($v) && (int) $v > 0) {
                return (int) $v;
            }
        }
        if (preg_match('#^data-factory/cube/apps/(\d+)(/|$)#', (string) GatewayIdentity::apiPath($request), $m) === 1) {
            return (int) $m[1];
        }

        return 0;
    }

    /**
     * docgen（docgen/*）落在哪些系统：建规则看请求体；其余按 id 问 docgen 解析口（来源、目标都算）。
     * 表来自子任务 C 的「docgen 对外写接口 → system_id 取法」。
     *
     * @return list<int>|null  null = 不是需要管的 docgen 接口；[] = 认不出
     */
    public static function docgenTargets(Request $request, string $method, string $path): ?array
    {
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        $sub = substr($path, strlen('docgen/'));
        $pick = static fn (array $ids): array => array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));

        if ($sub === 'rules' && $method === 'POST') {
            return $pick([$request->input('source_system_id'), $request->input('target_system_id')]);
        }
        if (preg_match('#^rules/(\d+)(/(enable|disable))?$#', $sub, $m) === 1) {
            return MarketClient::docgenSystems($companyId, $userId, 'rule', $m[1]) ?? $pick([$request->input('source_system_id'), $request->input('target_system_id')]);
        }
        if ($sub === 'preview') {
            $rid = (string) (int) $request->input('rule_id', 0);

            return $rid !== '0' ? (MarketClient::docgenSystems($companyId, $userId, 'rule', $rid) ?? []) : [];
        }
        if ($sub === 'run') {
            $token = (string) $request->input('run_token', '');

            return $token !== '' ? (MarketClient::docgenSystems($companyId, $userId, 'run_token', $token) ?? []) : [];
        }
        if (preg_match('#^jobs/(\d+)/items/\d+/retry$#', $sub, $m) === 1) {
            return MarketClient::docgenSystems($companyId, $userId, 'job', $m[1]) ?? [];
        }
        if (preg_match('#^(triggers|writebacks|follows)/(\d+)/retry$#', $sub, $m) === 1) {
            return MarketClient::docgenSystems($companyId, $userId, rtrim($m[1], 's'), $m[2]) ?? [];
        }
        if ($sub === 'links/follow') {
            return $pick([$request->input('system_id')]);
        }
        if (preg_match('#^links/(\d+)/void$#', $sub, $m) === 1) {
            return MarketClient::docgenSystems($companyId, $userId, 'link', $m[1]) ?? [];
        }

        return null;
    }
}
