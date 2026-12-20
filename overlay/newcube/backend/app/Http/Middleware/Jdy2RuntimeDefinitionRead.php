<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\RuntimeDefinitionFields;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（FD8 修复 E02 F-02 / E03 P0-1）：运行态读表单定义不再要求「可搭建」。
 * 挂在 GET /api/v1/forms/designer/definitions 上（Jdy2FormsGuardServiceProvider）。
 *
 * 问题：上游 FormsEngineController::showDesignerDefinition 按「系统+栏目」或「定义号」取定义时一律要求
 * DesignableSystemAuthorizer（搭建范围），而数据管理页（loadFormContext）、审批详情（loadApprovalFormSchema）、
 * 批量打印、选择数据弹窗这些**运行态**页面取表单结构走的就是这条接口——普通员工打开已发布表单看到
 * 「未找到该栏目的表单定义」，审批人看到「暂无表单字段快照」。
 *
 * 做法（不改上游控制器）：有搭建权限的照旧交给控制器；没有的，按运行态权限判断能不能**只读**这份定义：
 *   1. 对定义所属栏目有发布授权（company-service publish/effective-access 的 can_read 或 can_create，
 *      即「可见 / 可填」）——填表、看列表、打印、选择数据都属于这种；
 *   2. 或者是这个栏目上审批流程的参与人（发起人、审批人、抄送人，问 workflow-service 的内部只读入口）——
 *      审批人不一定是栏目的发布成员。
 * 满足其一就由本中间件直接向 forms-service 取定义并原样返回；都不满足交回控制器（照旧 403）。
 *
 * 不放开的：mongo_object_id 方式（只有设计器用）、保存（POST 不经过这里，仍要求搭建权限）、
 * 设计器自己的接口（栏目树、designable 列表）。所以员工能看到表单、填表，但进不了设计器保存任何东西。
 * 按定义号取时以 forms-service 核对出的归属为准（Jdy2FormsGuardSupport::definitionScope），请求里带的 system_id 不作数；
 * 返回前再核对一次回包里的 system_id / column_id 与核对出的一致。
 *
 * 开关：config('jdy2_forms.runtime_definition_read')，.env JDY2_FORMS_RUNTIME_DEF_READ=off 可关（回到修复前）。
 */
class Jdy2RuntimeDefinitionRead
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote'
            || ! (bool) config('jdy2_forms.runtime_definition_read', true)
            || ! in_array(strtoupper($request->getRealMethod()), ['GET', 'HEAD'], true)) {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $next($request);
        }

        $definitionId = self::positiveInt($request->query('definition_id'));
        $systemId = self::positiveInt($request->query('system_id'));
        $columnId = self::positiveInt($request->query('column_id'));
        $mongo = $request->query('mongo_object_id');
        if (is_string($mongo) && trim($mongo) !== '') {
            return $next($request);
        }
        $byDefinition = $definitionId > 0 && $columnId === 0;
        $byPair = $definitionId === 0 && $systemId > 0 && $columnId > 0;
        if (! $byDefinition && ! $byPair) {
            // 参数组合不对，控制器回 422
            return $next($request);
        }

        if ($byDefinition) {
            $scope = Jdy2FormsGuardSupport::definitionScope($request, $definitionId);
            if ($scope instanceof JsonResponse) {
                return $next($request);
            }
            $systemId = $scope['system_id'];
            $columnId = $scope['column_id'];
        }

        // 有搭建权限的照旧走控制器（行为不变）
        $design = Jdy2FormsGuardSupport::canDesignApp($request, $systemId);
        if ($design instanceof JsonResponse || $design === true) {
            return $next($request);
        }

        $via = $this->runtimeAccess($companyId, $userId, $systemId, $columnId);
        if ($via === null) {
            return $next($request);
        }

        $query = $byDefinition ? ['definition_id' => $definitionId] : ['system_id' => $systemId, 'column_id' => $columnId];
        try {
            $r = Http::timeout(30)->acceptJson()
                ->withHeaders(Jdy2FormsGuardSupport::formsHeaders($request, $byDefinition ? 0 : $systemId))
                ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/designer/definitions', $query);
        } catch (\Throwable) {
            return response()->json(['message' => '表单服务暂时不可用，请稍后重试'], 502);
        }
        $body = $r->json();
        if (! $r->successful() || ! is_array($body)) {
            return response()->json(is_array($body) ? $body : ['message' => '读取表单定义失败'], $r->status() >= 400 ? $r->status() : 502);
        }
        $def = is_array($body['definition'] ?? null) ? $body['definition'] : [];
        if ((int) ($def['system_id'] ?? 0) !== $systemId || (int) ($def['column_id'] ?? 0) !== $columnId) {
            Log::warning('jdy2.runtime_definition.scope_mismatch', [
                'company_id' => $companyId, 'system_id' => $systemId, 'column_id' => $columnId, 'definition_id' => $definitionId,
            ]);

            return Jdy2FormsGuardSupport::forbidden('该应用不在表单设计器可用范围内');
        }

        // 员工用不着的隐藏字段不给（S05-10）
        if (is_array($body['schema']['fieldSchema'] ?? null)) {
            $body['schema']['fieldSchema'] = RuntimeDefinitionFields::forEmployee($body['schema']['fieldSchema']);
        }

        return response()->json($body, $r->status());
    }

    /**
     * 运行态能不能读这个栏目的定义；能就返回依据（column / approval），不能返回 null。
     * 只缓存「能」的结果 60 秒（批量打印、审批列表会连发请求）；不能的不缓存，授权后立刻生效。
     */
    private function runtimeAccess(int $companyId, int $userId, int $systemId, int $columnId): ?string
    {
        $key = 'jdy2:rt-def:'.$companyId.':'.$userId.':'.$systemId.':'.$columnId;
        try {
            $hit = Cache::get($key);
            if (is_string($hit) && $hit !== '') {
                return $hit;
            }
        } catch (\Throwable) {
            // 缓存不可用就直接问
        }

        $via = null;
        if ($this->columnAccess($companyId, $userId, $systemId, $columnId)) {
            $via = 'column';
        } elseif ($this->approvalParticipant($companyId, $userId, $systemId, $columnId)) {
            $via = 'approval';
        }
        if ($via !== null) {
            try {
                Cache::put($key, $via, 60);
            } catch (\Throwable) {
            }
        }

        return $via;
    }

    /** 栏目发布授权里「可见」或「可填」 */
    private function columnAccess(int $companyId, int $userId, int $systemId, int $columnId): bool
    {
        try {
            $r = Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/publish/effective-access');
        } catch (\Throwable) {
            return false;
        }

        return $r->successful() && (! empty($r->json('can_read')) || ! empty($r->json('can_create')));
    }

    /** 这个栏目上有没有我发起、要我审批或抄送给我的流程（workflow-service 内部只读入口） */
    private function approvalParticipant(int $companyId, int $userId, int $systemId, int $columnId): bool
    {
        $base = rtrim((string) config('atomic.workflow_url', ''), '/');
        if ($base === '') {
            return false;
        }
        try {
            $r = Http::timeout(10)->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get($base.'/api/v1/internal/jdy2/approval/participation', ['system_id' => $systemId, 'column_id' => $columnId]);
        } catch (\Throwable) {
            return false;
        }

        return $r->successful() && $r->json('participant') === true;
    }

    private static function positiveInt(mixed $v): int
    {
        $n = filter_var($v, FILTER_VALIDATE_INT);

        return $n !== false && $n > 0 ? (int) $n : 0;
    }
}
