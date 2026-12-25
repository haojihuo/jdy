<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2DelegationPartnerClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：「修改已有系统」委托期间，生产里被锁系统的结构不许改（P5 §3、§7「设计锁」；契约 Z10）。
 * 由 Jdy2DelegationServiceProvider 推进 api 组，排在 Jdy2DelegationGuard 之后。
 *
 * 为什么要锁：伙伴在沙箱里改的是「基线」那一刻的克隆，发布时按两方差异合并；生产这期间要是也改了结构，
 * 合并会覆盖掉企业自己的改动。一期不做三方合并，所以期间生产只能录数据、不能改结构。超管可在委托里「强制解锁」（partner-service）。
 *
 * 拦哪些（只看写方法）：
 *   表单定义保存         POST forms/designer/definitions               （system_id 在请求体）
 *   系统改名 / 删除      PUT|DELETE system-apps/{sid}
 *   栏目写               POST system-apps/{sid}/columns、PUT …/columns/{id}/name|move、DELETE …/columns/{id}、POST …/restore
 *   看板 / 聚合页定义    POST system-apps/{sid}/columns/{cid}/dashboard/definition、…/aggregate/definition
 *   旧式栏目写           PUT columns/{id}/name|move、DELETE columns/{id}、POST columns/{id}/restore（只认 X-System-Id 头；
 *                        没带头又有锁时按「可能是被锁系统」拦，宁可多拦）
 *   审批流写             approval-flows*（非 GET）                    （system_id 在参数里，同 Jdy2ApprovalFlowGuard）
 *   打印模板写           print-templates*（非 GET，导出除外）          （X-System-Id 头，同 Jdy2PrintGuard）
 *   发布配置 / 访问成员  PUT system-apps/{sid}/columns/{cid}/publish、PUT system-apps/{sid}/access-members
 * 委托请求也过这里（排在 Jdy2DelegationGuard 之后，白名单已先拦过一遍）：沙箱企业通常没有锁，但锁状态不明时同样按下条处理。
 *
 * partner-service 不可用、拿不到新鲜锁清单时：
 *   1. 有最近一次成功拿到的锁清单（默认一天内）→ 按它判；
 *   2. 连副本都没有 → 当前请求是委托 token，或网关本地记得这家企业 24 小时内有生效委托（Jdy2DelegationPartnerClient::
 *      hasActiveDelegation）→ fail-closed，回 503 DESIGN_LOCK_UNKNOWN；
 *   3. 其余普通企业放行并告警——它们与委托无关，不能因为 partner-service 宕机就让全平台都改不了表单。
 * W2（F §5-14）：第 2 条的「有生效委托」不再只看缓存，还看落盘标记（partner-service 推送的 active + 网关观察到的
 * observed，见 Jdy2DelegationActiveStore），网关缓存被清空时也不会把正被委托的企业当成普通企业放行。
 */
class Jdy2DelegationDesignLock
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote' || ! (bool) config('jdy2_delegation.design_lock', true)) {
            return $next($request);
        }
        $method = strtoupper($request->getRealMethod());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }
        $companyId = GatewayIdentity::companyId($request);
        if ($companyId <= 0) {
            return $next($request);
        }
        $path = GatewayIdentity::apiPath($request);
        if ($path === null) {
            return $next($request);
        }

        $target = $this->targetSystem($request, $method, $path);
        if ($target === null) {
            return $next($request);
        }

        $locks = Jdy2DelegationPartnerClient::designLocks($companyId);
        if ($locks === null) {
            if ($request->attributes->has(Jdy2DelegationGuard::ATTR) || Jdy2DelegationPartnerClient::hasActiveDelegation($companyId)) {
                return response()->json([
                    'code' => 'DESIGN_LOCK_UNKNOWN',
                    'message' => '暂时无法确认该系统是否正被服务商委托修改，结构修改已暂停，请稍后重试（录入数据不受影响）',
                    'data' => null,
                ], 503)->header('Retry-After', '30');
            }
            $this->warnOnce($companyId);

            return $next($request);
        }
        if ($locks === []) {
            return $next($request);
        }

        $hits = [];
        foreach ($locks as $lock) {
            $sid = (int) ($lock['system_id'] ?? 0);
            if ($sid > 0 && ($target === 0 || $sid === $target)) {
                $hits[] = $lock;
            }
        }
        if ($hits === []) {
            return $next($request);
        }

        $first = $hits[0];

        return response()->json([
            'code' => 'DESIGN_LOCKED_BY_DELEGATION',
            'message' => '该系统正在由服务商委托修改（委托单 '.($first['delegation_no'] ?? $first['delegation_id'] ?? '').'），期间只能录入数据、不能修改结构；如需紧急修改请由超级管理员在委托详情中强制解锁',
            'data' => [
                'delegation_id' => (int) ($first['delegation_id'] ?? 0),
                'delegation_no' => $first['delegation_no'] ?? null,
                'expected_end_at' => $first['expected_end_at'] ?? null,
                'system_ids' => array_values(array_unique(array_map(static fn ($l) => (int) ($l['system_id'] ?? 0), $hits))),
            ],
        ], 423);
    }

    /**
     * 这次写操作改的是哪个系统的结构。
     *
     * @return int|null null = 不是设计写接口；0 = 是，但认不出系统（有锁就拦）
     */
    private function targetSystem(Request $request, string $method, string $path): ?int
    {
        if ($path === 'forms/designer/definitions' && $method === 'POST') {
            return max(0, (int) $request->input('system_id', 0));
        }
        if (preg_match('#^system-apps/(\d+)/(close|destroy)$#', $path, $m) === 1) { // jdy2-close: lock
            return (int) $m[1];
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
        // 发布配置（谁能看、数据范围）与系统访问成员也是「结构」：发布合并时会被沙箱版本覆盖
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

    private function warnOnce(int $companyId): void
    {
        try {
            if (! Cache::add('jdy2:dlg:locks-warn:'.$companyId, 1, 60)) {
                return;
            }
        } catch (Throwable) {
        }
        Log::warning('jdy2.delegation.design_lock_unknown', [
            'company_id' => $companyId,
            'hint' => 'partner-service 不可用且没有可用的锁清单副本，设计写操作按无锁放行',
        ]);
    }
}
