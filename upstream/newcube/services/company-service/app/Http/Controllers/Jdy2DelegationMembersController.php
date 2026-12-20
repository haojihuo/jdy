<?php

namespace App\Http\Controllers;

use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Delegation\DelegateMemberConflict;
use App\Support\Jdy2\Delegation\DelegateMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托影子成员与委托上下文的内部接口（调用方 partner-service）。
 *   PUT    /api/v1/internal/jdy2/delegate-members
 *   DELETE /api/v1/internal/jdy2/delegate-members?company_id&delegation_id[&user_id]
 *   GET    /api/v1/internal/jdy2/delegate/accessible-systems?company_id&user_id&delegation_id
 *   GET    /api/v1/internal/jdy2/delegate/visible-tree?company_id&user_id&delegation_id&system_id
 */
class Jdy2DelegationMembersController extends Controller
{
    public function replace(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'company_id' => 'required|integer|min:1',
            'delegation_id' => 'required|integer|min:1',
            'delegation_no' => 'nullable|string|max:64',
            'partner_subject_id' => 'nullable|integer|min:0',
            'partner_name' => 'nullable|string|max:128',
            'target_kind' => 'required|string|in:sandbox,production',
            'expires_at' => 'required|date',
            'scope' => 'present|array',
            'scope.systems' => 'nullable|array|max:200',
            'scope.systems.*.system_id' => 'required|integer|min:1',
            'scope.systems.*.mode' => 'nullable|string|in:data,modify,new,reference_only',
            'scope.systems.*.columns' => 'nullable|array|max:1000',
            'scope.systems.*.columns.*.column_id' => 'required|integer|min:1',
            'scope.systems.*.columns.*.ops' => 'nullable|array',
            'scope.systems.*.columns.*.ops.*' => 'string|in:view,create,update,delete',
            'members' => 'present|array|max:200',
            'members.*.user_id' => 'required|integer|min:1',
            'members.*.display_name' => 'nullable|string|max:64',
            'members.*.role' => 'nullable|string|max:32',
        ]);
        if ($v->fails()) {
            return self::fail('VALIDATION_FAILED', '参数错误', 422, ['errors' => $v->errors()]);
        }
        try {
            $result = DelegateMembers::replace($v->validated());
        } catch (DelegateMemberConflict $e) {
            return self::fail($e->errorCode, $e->getMessage(), 409, $e->context);
        } catch (Throwable $e) {
            Log::error('jdy2.delegation.members_failed', ['error' => $e->getMessage()]);

            return self::fail('UPSTREAM_UNAVAILABLE', '影子成员处理失败', 503);
        }

        return self::ok($result);
    }

    public function remove(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'company_id' => 'required|integer|min:1',
            'delegation_id' => 'required|integer|min:1',
            'user_id' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return self::fail('VALIDATION_FAILED', '参数错误', 422, ['errors' => $v->errors()]);
        }
        $d = $v->validated();
        try {
            $removed = DelegateMembers::remove((int) $d['company_id'], (int) $d['delegation_id'], isset($d['user_id']) ? (int) $d['user_id'] : null);
        } catch (Throwable $e) {
            Log::error('jdy2.delegation.members_remove_failed', ['error' => $e->getMessage()]);

            return self::fail('UPSTREAM_UNAVAILABLE', '影子成员移除失败', 503);
        }

        return self::ok(['removed' => $removed]);
    }

    public function accessibleSystems(Request $request): JsonResponse
    {
        $row = $this->member($request);
        if ($row instanceof JsonResponse) {
            return $row;
        }
        $scope = DelegateMembers::scopeOf($row);
        $companyId = (int) $row->company_id;
        try {
            app(TenantMysqlMigrationService::class)->ensureSchema($companyId);
            $query = SystemApp::query()->orderBy('id');
            if (! $scope->isSandbox()) {
                $query->whereIn('id', $scope->systemIds() === [] ? [0] : $scope->systemIds());
            }
            $systems = $query->get(['id', 'name', 'icon'])->map(static fn ($s) => [
                'id' => (int) $s->id, 'name' => (string) $s->name, 'icon' => $s->icon,
            ])->values()->all();
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.accessible_failed', ['error' => $e->getMessage()]);

            return self::fail('UPSTREAM_UNAVAILABLE', '系统列表暂时无法读取', 503);
        }

        return self::ok(['systems' => $systems]);
    }

    public function visibleTree(Request $request): JsonResponse
    {
        $row = $this->member($request);
        if ($row instanceof JsonResponse) {
            return $row;
        }
        $systemId = (int) $request->query('system_id', 0);
        $scope = DelegateMembers::scopeOf($row);
        if ($systemId <= 0 || (! $scope->isSandbox() && ! $scope->hasSystem($systemId))) {
            return self::fail('DELEGATE_OUT_OF_SCOPE', '该系统不在委托范围内', 403);
        }
        try {
            app(TenantMysqlMigrationService::class)->ensureSchema((int) $row->company_id);
            $svc = app(SystemColumnService::class);
            $tree = $scope->isSandbox() ? $svc->tree($systemId) : $svc->treeKeepingColumnIds($systemId, $scope->columnIds($systemId));
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.tree_failed', ['error' => $e->getMessage()]);

            return self::fail('UPSTREAM_UNAVAILABLE', '栏目树暂时无法读取', 503);
        }

        return self::ok(['tree' => $tree]);
    }

    private function member(Request $request): object
    {
        $companyId = (int) $request->query('company_id', 0);
        $userId = (int) $request->query('user_id', 0);
        $delegationId = (int) $request->query('delegation_id', 0);
        $row = DelegateMembers::active($companyId, $userId, $delegationId);

        return $row ?? self::fail('DELEGATE_CONTEXT_INVALID', '委托身份无效或已结束', 404);
    }

    /** @param array<string, mixed> $data */
    private static function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data]);
    }

    /** @param array<string, mixed> $extra */
    private static function fail(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $extra === [] ? null : $extra], $status);
    }
}
