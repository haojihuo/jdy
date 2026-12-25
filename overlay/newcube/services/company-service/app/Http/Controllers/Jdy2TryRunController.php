<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use App\Support\Jdy2\Sandbox\SandboxDatabases;
use App\Support\Jdy2\TryRun\OrgGaps;
use App\Support\Jdy2\TryRun\TryRunRefused;
use App\Support\Jdy2\TryRun\TryRunRoom;
use App\Support\Jdy2\TryRun\TryRunStaff;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** jdy2 overlay 新增文件（AI 换角色试用，契约 product/88 §10）：沙箱登记只读查询，和试用间专用的三个口。 */
class Jdy2TryRunController
{
    /** 按企业号查登记：是不是沙箱、现在什么状态。查不到登记是 404；查询出错是 503，调用方不能把它当成「不是」 */
    public function show(int $id): JsonResponse
    {
        return $this->registry(static fn () => DB::table(SandboxCompanies::TABLE)->where('company_id', $id)->first());
    }

    /** 按委托号查最近一间（建失败会重建，同一个委托号可能有几间） */
    public function byDelegation(int $delegationId): JsonResponse
    {
        return $this->registry(static fn () => DB::table(SandboxCompanies::TABLE)->where('delegation_id', $delegationId)->orderByDesc('id')->first());
    }

    public function staff(Request $request, TryRunStaff $staff, int $id): JsonResponse
    {
        $in = $request->validate([
            'delegation_id' => 'required|integer',
            'departments' => 'required|array|min:1|max:20', 'departments.*.code' => 'required|string|max:32',
            'departments.*.name' => ['required', 'string', 'max:60', 'starts_with:试用-'], 'departments.*.parent' => 'present|nullable|string|max:32',
            'people' => 'required|array|min:1|max:19', 'people.*.user_id' => 'required|integer', 'people.*.name' => ['required', 'string', 'max:60', 'starts_with:试用-'],
            'people.*.dept' => 'required|string|max:32', 'people.*.heads' => 'sometimes|array|max:20', 'people.*.heads.*' => 'string|max:32',
        ]);

        return $this->guarded(fn (): array => $staff->place(TryRunRoom::ready($id, (int) $in['delegation_id']), array_values($in['departments']), array_values($in['people'])));
    }

    public function open(Request $request, TryRunStaff $staff, int $id): JsonResponse
    {
        $in = $request->validate(['delegation_id' => 'required|integer', 'system_id' => 'required|integer|min:1',
            'user_ids' => 'required|array|min:1|max:19', 'user_ids.*' => 'required|integer']);

        return $this->guarded(fn (): array => ['opened' => $staff->open(TryRunRoom::ready($id, (int) $in['delegation_id']), (int) $in['system_id'], array_map('intval', $in['user_ids']))]);
    }

    /** 客户真实企业，只读 */
    public function orgGaps(Request $request, OrgGaps $gaps): JsonResponse
    {
        $in = $request->validate(['system_id' => 'sometimes|nullable|integer|min:1']);
        $cid = (int) $request->headers->get('X-Company-Id', 0);
        if (! Company::query()->whereKey($cid)->where('provision_status', 'ready')->exists()) {
            return $this->fail('COMPANY_NOT_FOUND', '企业不存在或还没开通', 404);
        }

        return $this->guarded(static fn (): array => $gaps->read($cid, isset($in['system_id']) ? (int) $in['system_id'] : null));
    }

    /** @param Closure(): ?object $find */
    private function registry(Closure $find): JsonResponse
    {
        try {
            $row = $find();
            if ($row === null) {
                return $this->fail('SANDBOX_NOT_FOUND', '没有这条沙箱登记', 404);
            }
            $cid = (int) $row->company_id;
            if (! SandboxCompanies::matches($cid, (int) $row->delegation_id)) {
                // 清公共表、计费登记都来这里问；对不上就谁也别照着动
                Log::critical('jdy2.sandbox.registry_mismatch', ['company_id' => $cid, 'delegation_id' => $row->delegation_id]);

                return $this->fail('SANDBOX_REGISTRY_MISMATCH', '登记的企业和企业主表对不上', 409);
            }
            $left = null;
            if (in_array($row->status, [SandboxCompanies::DESTROYING, 'destroyed'], true)) {
                try {
                    $left = app(SandboxDatabases::class)->remaining(app(TenantConnectionManager::class)->tenantMysqlDatabaseName($cid));
                } catch (Throwable) {
                    $left = null;   // 查不了库还在不在：如实给 null，不能说「没了」
                }
            }

            return $this->ok(['company_id' => $cid, 'origin_company_id' => (int) $row->parent_company_id, 'delegation_id' => (int) $row->delegation_id,
                'status' => (string) $row->status, 'provision_status' => Company::query()->whereKey($cid)->value('provision_status'),
                'destroyed_at' => $row->destroyed_at === null ? null : (string) $row->destroyed_at, 'remaining' => $left]);
        } catch (Throwable $e) {
            Log::error('jdy2.tryrun.registry_unreadable', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return $this->fail('SANDBOX_REGISTRY_UNREADABLE', '登记表暂时读不到', 503);
        }
    }

    /** @param Closure(): array<string, mixed> $do */
    private function guarded(Closure $do): JsonResponse
    {
        try {
            return $this->ok($do());
        } catch (TryRunRefused $e) {
            Log::warning('jdy2.tryrun.refused', ['why' => $e->reason]);

            return $this->fail($e->reason, $e->getMessage(), $e->status);
        } catch (Throwable $e) {
            Log::error('jdy2.tryrun.failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return $this->fail('TRYRUN_FAILED', '没有做成', 503);
        }
    }

    private function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function fail(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
