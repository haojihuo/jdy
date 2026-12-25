<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Menus\AdminPermService;
use App\Domain\SystemApps\CubeSystemQuotaExceededException;
use App\Domain\SystemApps\Jdy2Close\CloseException;
use App\Domain\SystemApps\Jdy2Close\CloseSchema;
use App\Domain\SystemApps\Jdy2Close\SystemLifecycle;
use App\Domain\SystemApps\Jdy2Close\TrashIndex;
use App\Domain\SystemApps\Jdy2Close\TrashList;
use App\Jdy2Billing\BillingDenied;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §3）。
 * 企业侧：网关带 X-Company-Id / X-User-Id 转发进来，搭建权限在网关核过；最后的删除在这里再核一次企业超级管理员。
 * 平台侧：custops 双人审批通过后调，口令见 Jdy2CustomerOpsToken。
 */
class Jdy2SystemCloseController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $migrations,
        private readonly SystemLifecycle $systems,
        private readonly TrashIndex $index,
    ) {}

    /** 已关闭、已删除的系统编号，给网关闸门用 */
    public function states(Request $request): JsonResponse
    {
        return $this->enterprise($request, fn (): array => $this->systems->states());
    }

    /** 关闭前的影响清单里，企业库这边能查到的部分 */
    public function activity(Request $request, int $id): JsonResponse
    {
        return $this->enterprise($request, fn (): array => $this->systems->activity($id));
    }

    public function close(Request $request, int $id): JsonResponse
    {
        return $this->enterprise($request, fn (int $c, int $u): array => $this->systems->close($id, $u), true);
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        return $this->enterprise($request, fn (int $c, int $u): array => $this->systems->reopen($id, $u), true);
    }

    public function destroy(Request $request, int $id, AdminPermService $perms): JsonResponse
    {
        return $this->enterprise($request, function (int $companyId, int $userId) use ($request, $id, $perms): array {
            if ($perms->getPermissionLevel($companyId, $userId) !== IamUser::PERMISSION_SUPER_ADMIN) {
                throw new CloseException(403, 'SUPER_ADMIN_ONLY', '只有企业超级管理员可以删除系统');
            }
            $text = $request->input('confirm_text');
            if (! SystemLifecycle::confirmed(is_string($text) ? $text : null)) {
                throw new CloseException(422, 'SYSTEM_CONFIRM_TEXT', '请完整输入：'.SystemLifecycle::CONFIRM_TEXT);
            }

            return $this->systems->destroy($companyId, $id, $userId);
        }, true);
    }

    // ---- 平台侧 ----

    public function trashList(Request $request, TrashList $list): JsonResponse
    {
        return $this->ok($list->page($request->query()) + ['months' => $this->index->months(), 'purge_enabled' => (bool) config('jdy2_system_close.purge_enabled', false)]);
    }

    public function trashShow(int $cid, int $tid, TrashList $list): JsonResponse
    {
        $row = $list->one($cid, $tid);

        return $row === null ? $this->fail(404, 'SYSTEM_TRASH_NOT_FOUND', '没有找到这条留底记录') : $this->ok($row);
    }

    public function settings(): JsonResponse
    {
        return $this->ok($this->index->settings());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $in = $request->validate(['months' => 'required|integer|min:1|max:60', 'reason' => 'required|string|max:500', 'operator_user_id' => 'sometimes|nullable|integer|min:0']);
        $before = $this->index->months();
        $this->index->setMonths((int) $in['months'], ($in['operator_user_id'] ?? 0) ?: null, trim((string) $in['reason']));

        return $this->ok(['months' => $this->index->months(), 'before' => $before]);
    }

    public function trashAction(Request $request, int $cid, int $tid, string $op): JsonResponse
    {
        $in = $request->validate([
            'reason' => 'required|string|max:500',
            'months' => $op === 'extend' ? 'required|integer|min:1|max:24' : 'sometimes',
            'op_key' => 'sometimes|nullable|string|max:64',
            'operator_user_id' => 'sometimes|nullable|integer|min:0',
            'ops_request_id' => 'sometimes|nullable|integer|min:1',
        ]);

        return $this->run($cid, function () use ($cid, $tid, $op, $in): array {
            $out = $op === 'recover'
                ? $this->systems->recover($cid, $tid, ($in['operator_user_id'] ?? 0) ?: null)
                : $this->systems->extend($cid, $tid, (int) $in['months'], (string) ($in['op_key'] ?? ''));
            Log::info('jdy2.system_close.'.$op, ['company_id' => $cid, 'trash_id' => $tid, 'ops_request_id' => $in['ops_request_id'] ?? null]);

            return $out;
        }, true);
    }

    // ---- 共用 ----

    private function enterprise(Request $request, Closure $fn, bool $needUser = false): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id');
        $userId = (int) $request->header('X-User-Id');
        if ($companyId <= 0 || ($needUser && $userId <= 0)) {
            return $this->fail(422, 'MISSING_AUTH_CONTEXT', '缺少企业或用户信息');
        }

        return $this->run($companyId, fn () => $fn($companyId, $userId), false);
    }

    private function run(int $companyId, Closure $fn, bool $wrap): JsonResponse
    {
        $company = $this->companies->getById($companyId);
        if ($company === null) {
            return $this->fail(404, 'COMPANY_NOT_FOUND', '企业不存在');
        }
        if (($company->provision_status ?? '') !== 'ready') {
            return $this->fail(409, 'COMPANY_NOT_READY', '该企业数据库尚未就绪');
        }
        try {
            $this->migrations->ensureSchema($companyId);
            if (! CloseSchema::tryEnsure(TenantConnectionManager::MYSQL_CONNECTION)) {
                throw new CloseException(503, 'SYSTEM_CLOSE_NOT_READY', '关闭系统的功能还在准备，请稍后再试');
            }
            $out = $fn();
        } catch (CloseException $e) {
            return $this->fail($e->http, $e->errorCode, $e->getMessage());
        } catch (CubeSystemQuotaExceededException $e) {
            return $this->fail(409, 'RECOVER_QUOTA_SYSTEMS', $e->getMessage());
        } catch (BillingDenied $e) {
            return $this->fail($e->status, (string) ($e->body['code'] ?? 'QUOTA_EXCEEDED'), $e->getMessage());
        }

        return $wrap ? $this->ok($out) : response()->json($out);
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function fail(int $http, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $http, [], JSON_UNESCAPED_UNICODE);
    }
}
