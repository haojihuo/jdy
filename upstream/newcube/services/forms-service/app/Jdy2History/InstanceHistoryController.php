<?php

namespace App\Jdy2History;

use App\Http\Controllers\Controller;
use App\Http\Controllers\FormInstancesController;
use App\Jdy2\DefinitionScopeResolver;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\UTCDateTime;

/**
 * jdy2 overlay 新增文件（第四波 Z3）：修改历史的查询接口（forms-service 这一侧）。
 *
 *   GET /api/v1/forms/instances/history?definition_id=|system_id=&column_id=&mongo_instance_id=&page=&per_page=
 *       一条记录的历史，按时间倒序。权限 = 能看到这条记录的人：必须带网关算好的 X-Form-* 权限头（没带一律 403，
 *       不像上游实例接口那样「不带就不限」），can_read 为真，记录的创建人在 X-Form-Created-By-In 里，记录没被删。
 *       权限头的解析直接用上游 FormInstancesController::parseAccessFromRequest（同一份代码）。
 *   GET /api/v1/forms/instances/history/recent?definition_id=&page=&per_page=&actor_user_id=&field=&op=&from=&to=
 *       按表单查最近的修改（给表单管理员；网关另外要求「该系统的搭建者 / 超管」）。同样套数据范围：
 *       只返回创建人在可见范围内的记录的历史（含已删除记录的删除记录）。
 *
 * 两个路径都在 /api/v1/forms/instances/ 下，Jdy2FormAccessColumnGuard 会自动挂上（权限头对应的栏目必须和定义一致）。
 */
class InstanceHistoryController extends Controller
{
    public function __construct(
        private readonly HistoryStore $store,
        private readonly DefinitionScopeResolver $scopes,
        private readonly TenantConnectionManager $connections,
        private readonly AppObjectNames $names,
    ) {}

    public function instance(Request $request): JsonResponse
    {
        if (! InstanceHistoryRecorder::enabled()) {
            return response()->json(['code' => 'FORMS_HISTORY_DISABLED', 'message' => 'not found'], 404);
        }
        $v = Validator::make($request->query(), [
            'definition_id' => 'required_without:column_id|integer|min:1',
            'system_id' => 'required_without:definition_id|integer|min:1',
            'column_id' => 'required_without:definition_id|integer|min:1',
            'mongo_instance_id' => 'required|string|regex:/^[0-9a-fA-F]{24}$/',
            'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:'.(int) config('jdy2_form_history.max_per_page', 50),
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first()], 422);
        }
        [$companyId, $access, $scope, $err] = $this->context($request);
        if ($err !== null) {
            return $err;
        }
        $instanceId = strtolower((string) $request->query('mongo_instance_id'));

        try {
            if (! $this->visible($companyId, (int) $request->headers->get('X-System-Id', 0), $scope, $instanceId, $access)) {
                return response()->json(['message' => 'instance not found'], 404);
            }
            $page = (int) $request->query('page', 1);
            $perPage = (int) $request->query('per_page', 20);
            $result = $this->store->page($companyId, [
                'system_id' => $scope['system_id'],
                'column_id' => $scope['column_id'],
                'instance_id' => $instanceId,
            ], $page, $perPage);
        } catch (\Throwable $e) {
            Log::error('jdy2.form_history.query_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'query failed'], 500);
        }

        return response()->json($result + ['page' => $page, 'per_page' => $perPage]);
    }

    public function recent(Request $request): JsonResponse
    {
        if (! InstanceHistoryRecorder::enabled()) {
            return response()->json(['code' => 'FORMS_HISTORY_DISABLED', 'message' => 'not found'], 404);
        }
        $v = Validator::make($request->query(), [
            'definition_id' => 'required_without:column_id|integer|min:1',
            'system_id' => 'required_without:definition_id|integer|min:1',
            'column_id' => 'required_without:definition_id|integer|min:1',
            'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:'.(int) config('jdy2_form_history.max_per_page', 50),
            'actor_user_id' => 'sometimes|nullable|integer|min:0',
            'field' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'op' => 'sometimes|nullable|string|in:'.implode(',', InstanceHistoryRecorder::OPS),
            'from' => 'sometimes|nullable|date_format:Y-m-d',
            'to' => 'sometimes|nullable|date_format:Y-m-d',
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first()], 422);
        }
        [$companyId, $access, $scope, $err] = $this->context($request);
        if ($err !== null) {
            return $err;
        }

        $filter = ['system_id' => $scope['system_id'], 'column_id' => $scope['column_id']];
        $ids = $access['created_by_user_ids'] ?? null;
        if (is_array($ids)) {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
            if ($ids === []) {
                return response()->json(['items' => [], 'total' => 0, 'page' => 1, 'per_page' => 0]);
            }
            $filter['instance_created_by'] = ['$in' => $ids];
        }
        if ($request->filled('actor_user_id')) {
            $filter['actor_user_id'] = (int) $request->query('actor_user_id');
        }
        if ($request->filled('field')) {
            $filter['changed_codes'] = (string) $request->query('field');
        }
        if ($request->filled('op')) {
            $filter['op'] = (string) $request->query('op');
        }
        $range = [];
        $tz = (string) config('jdy2_audit.business_timezone', 'Asia/Shanghai');
        if ($request->filled('from')) {
            $range['$gte'] = new UTCDateTime((new \DateTimeImmutable((string) $request->query('from').' 00:00:00', new \DateTimeZone($tz)))->getTimestamp() * 1000);
        }
        if ($request->filled('to')) {
            $range['$lt'] = new UTCDateTime((new \DateTimeImmutable((string) $request->query('to').' 00:00:00', new \DateTimeZone($tz)))->modify('+1 day')->getTimestamp() * 1000);
        }
        if ($range !== []) {
            $filter['at'] = $range;
        }

        $page = (int) $request->query('page', 1);
        $perPage = (int) $request->query('per_page', 20);
        try {
            $result = $this->store->page($companyId, $filter, $page, $perPage);
        } catch (\Throwable $e) {
            Log::error('jdy2.form_history.query_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'query failed'], 500);
        }

        return response()->json($result + ['page' => $page, 'per_page' => $perPage]);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>, 2: array{system_id: int, column_id: int}, 3: JsonResponse|null}
     */
    private function context(Request $request): array
    {
        $none = [0, [], ['system_id' => 0, 'column_id' => 0]];
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return [...$none, response()->json(['code' => 'MISSING_COMPANY_ID', 'message' => 'missing company'], 422)];
        }
        $access = $this->parseAccess($request);
        if ($access === null || ! ($access['can_read'] ?? false)) {
            return [...$none, response()->json(['message' => 'instance access denied'], 403)];
        }
        // 有 definition_id 按定义真实所属的栏目（Jdy2FormAccessColumnGuard 已核对过权限头和它一致）；
        // 没有就用请求里的 system_id + column_id——网关正是按这一对算的权限头，后面查记录也只认这个栏目里的记录。
        if ((int) $request->query('definition_id', 0) > 0) {
            $scope = $this->scopes->resolve($companyId, (int) $request->headers->get('X-System-Id', 0), (int) $request->query('definition_id'));
            if ($scope === null) {
                return [...$none, response()->json(['message' => 'definition_id not found'], 404)];
            }
            $givenSystem = (int) $request->query('system_id', 0);
            $givenColumn = (int) $request->query('column_id', 0);
            if (($givenSystem > 0 && $givenSystem !== $scope['system_id']) || ($givenColumn > 0 && $givenColumn !== $scope['column_id'])) {
                return [...$none, response()->json(['message' => 'instance access denied'], 403)];
            }
        } else {
            $scope = ['system_id' => (int) $request->query('system_id', 0), 'column_id' => (int) $request->query('column_id', 0)];
            if ($scope['system_id'] <= 0 || $scope['column_id'] <= 0) {
                return [...$none, response()->json(['message' => 'system_id and column_id are required'], 422)];
            }
        }

        return [$companyId, $access, $scope, null];
    }

    /** 和上游实例接口同一份权限头解析（私有方法，用反射调，不复制一套） */
    private function parseAccess(Request $request): ?array
    {
        $m = new \ReflectionMethod(FormInstancesController::class, 'parseAccessFromRequest');

        return $m->invoke(app(FormInstancesController::class), $request);
    }

    /**
     * 这条记录当前对这个人可见吗：和 FormInstanceService::resolveActiveInstance 一样按索引表查
     *（栏目对得上、创建人在可见范围、没删）。
     *
     * @param  array{system_id: int, column_id: int}  $scope
     */
    private function visible(int $companyId, int $headerSystemId, array $scope, string $instanceId, array $access): bool
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $this->connections->configureMysql($companyId);
            $table = $this->names->formInstancesIndex($headerSystemId);
            if (! Schema::connection($conn)->hasTable($table)) {
                return false;
            }
            $q = DB::connection($conn)->table($table)
                ->where('system_id', $scope['system_id'])
                ->where('column_id', $scope['column_id'])
                ->where('mongo_instance_id', $instanceId)
                ->where('status', '!=', 'deleted');
            $ids = $access['created_by_user_ids'] ?? null;
            if (is_array($ids)) {
                $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
                if ($ids === []) {
                    return false;
                }
                $q->whereIn('created_by', $ids);
            }

            return $q->exists();
        } catch (\Illuminate\Database\QueryException $e) {
            // 租户库不存在 / 不可用：核对不了就当看不到（拒绝），不报 500
            Log::warning('jdy2.form_history.visible_check_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return false;
        } finally {
            DB::purge($conn);
        }
    }
}
