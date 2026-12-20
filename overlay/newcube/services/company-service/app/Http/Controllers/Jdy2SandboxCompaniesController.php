<?php

namespace App\Http\Controllers;

use App\Domain\Companies\ProvisionDatabaseService;
use App\Models\Company;
use App\Models\Tenant\CompanyMenuEnable;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use App\Support\Jdy2\Sandbox\SandboxDatabases;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：沙箱企业建 / 销毁（P5 §3.2）。只有 partner-service 的 Sandbox 模块调。
 *
 * 建：companies 行 + 复用上游 ProvisionDatabaseService 建租户库（MySQL + Mongo、租户迁移、菜单）；
 *     **不建订阅、不走 users-service 的建企业链路**（没有任何平台账号是它的成员，影子成员由 F 包另加）。
 *     登记行先于建库写入（status=creating）：守卫和平台列表排除立刻生效；I 包的授权助手只认登记行 + 库存在。
 * 销毁：只对登记在册的沙箱执行 DROP（双重确认：登记行 + 库名必须是「前缀 + 这个 id」），然后写 destroyed_at。
 */
class Jdy2SandboxCompaniesController
{
    /** 沙箱里关掉的菜单（组织写、管理员权限、企业认证、一期不进沙箱的消息推送 / 二维码） */
    private const MENU_OFF = [
        'enterprise-cert', 'org-permission_admin-permission', 'org-permission_external-org', 'org-permission_external-permission',
        'org-permission_internal-org', 'basic-settings_message-push', 'basic-settings_qr-code',
    ];

    public function store(Request $request, ProvisionDatabaseService $provision): JsonResponse
    {
        $in = $request->validate([
            'origin_company_id' => ['required', 'integer', 'min:1'],
            'delegation_id' => ['required', 'integer', 'min:1'],
            'delegation_no' => ['sometimes', 'nullable', 'string', 'max:64'],
            // 应用市场审核沙箱（installer smoke_install / upgrade_drill）：试装要以一个超管身份写系统、表单（上游建系统要 X-User-Id > 0，
            // 写表单定义要该用户是本企业超管）。给了就把它记成创建人，上游建库时照常把创建人加成超管（OrgProvisionService::ensureCreatorIamUser）。
            // 伙伴委托沙箱不传，仍然「没有任何平台账号是它的成员」。
            'operator_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $origin = Company::query()->find((int) $in['origin_company_id']);
        if ($origin === null || SandboxCompanies::isSandbox((int) $origin->id)) {
            return $this->fail('COMPANY_NOT_FOUND', '客户企业不存在', 404);
        }

        // 幂等：同一张委托单已有未销毁的沙箱 → 原样返回（建库失败的可重试 provision）
        $row = DB::table(SandboxCompanies::TABLE)->where('delegation_id', (int) $in['delegation_id'])->whereNull('destroyed_at')->orderByDesc('id')->first();
        if ($row !== null && (int) $row->parent_company_id !== (int) $origin->id) {
            return $this->fail('STATE_CONFLICT', '这张委托单已有沙箱，且属于别的企业', 409);
        }
        if ($row === null) {
            $no = (string) ($in['delegation_no'] ?? '');
            $company = DB::transaction(function () use ($origin, $in, $no) {
                $c = Company::query()->create([
                    'name' => mb_substr('【沙箱】'.$origin->name.($no !== '' ? ' · '.$no : ''), 0, 255),
                    'code' => 'sbx-'.(int) $in['delegation_id'].'-'.Str::lower(Str::random(8)),
                    'identity_type' => $origin->identity_type,
                    'status' => 'active',
                    'registered_at' => now(),
                    'provision_status' => 'creating',
                    'creator_user_id' => isset($in['operator_user_id']) ? (int) $in['operator_user_id'] : null,
                ]);
                DB::table(SandboxCompanies::TABLE)->insert([
                    'company_id' => $c->id, 'parent_company_id' => $origin->id, 'delegation_id' => (int) $in['delegation_id'],
                    'delegation_no' => $no, 'status' => 'creating', 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $c;
            });
            SandboxCompanies::forget((int) $company->id);
            $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $company->id)->first();
        }
        $company = Company::query()->findOrFail((int) $row->company_id);

        if ($row->status !== 'ready') {
            $r = $provision->provision($company);
            if (($r['status'] ?? '') !== 'ready') {
                DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->update(['status' => 'failed', 'error' => mb_substr((string) ($r['error'] ?? $r['message'] ?? ''), 0, 1000), 'updated_at' => now()]);

                return $this->fail('SANDBOX_PROVISION_FAILED', '沙箱企业的租户库没有建成：'.($r['message'] ?? ''), 409, ['company_id' => (int) $company->id, 'status' => $r['status'] ?? null]);
            }
            $this->restrictMenus((int) $company->id);
            DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->update(['status' => 'ready', 'error' => null, 'updated_at' => now()]);
        }

        return $this->ok(['sandbox_company_id' => (int) $company->id, 'name' => (string) $company->name, 'status' => 'ready', 'mysql_database' => (string) $company->mysql_database]);
    }

    public function destroy(int $id): JsonResponse
    {
        $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $id)->first();
        if ($row === null) {
            // 不是沙箱：绝不删库
            return $this->fail('NOT_A_SANDBOX', '这家企业不是沙箱，拒绝销毁', 404);
        }
        if ($row->destroyed_at !== null) {
            return $this->ok(['sandbox_company_id' => $id, 'destroyed_at' => (string) $row->destroyed_at, 'replayed' => true]);
        }
        $db = app(TenantConnectionManager::class)->tenantMysqlDatabaseName($id);
        $expected = (string) config('tenant.db_prefix', 'company_').$id;
        if ($db !== $expected || preg_match('/^[A-Za-z0-9_]+_\d+$/', $db) !== 1) {
            return $this->fail('NOT_A_SANDBOX', '租户库名不符合预期，拒绝销毁', 409);
        }
        try {
            app(SandboxDatabases::class)->drop($db);
        } catch (Throwable $e) {
            Log::error('jdy2.sandbox.destroy_failed', ['company_id' => $id, 'error' => $e->getMessage()]);
            DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->update(['error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);

            return $this->fail('SANDBOX_DESTROY_FAILED', '销毁沙箱租户库失败，可重试', 502);
        }
        $now = now();
        DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->update(['status' => 'destroyed', 'destroyed_at' => $now, 'error' => null, 'updated_at' => $now]);
        Company::query()->where('id', $id)->update(['status' => 'cancelled', 'provision_status' => 'failed', 'provision_error' => 'jdy2 sandbox destroyed', 'updated_at' => $now]);
        SandboxCompanies::forget($id);
        Log::info('jdy2.sandbox.destroyed', ['company_id' => $id, 'delegation_id' => $row->delegation_id]);

        return $this->ok(['sandbox_company_id' => $id, 'destroyed_at' => $now->toIso8601String(), 'replayed' => false]);
    }

    private function restrictMenus(int $companyId): void
    {
        try {
            app(TenantConnectionManager::class)->configureMysql($companyId);
            CompanyMenuEnable::query()->where('company_id', $companyId)->whereIn('route_key', self::MENU_OFF)->update(['is_enabled' => 0, 'updated_at' => now()]);
        } catch (Throwable $e) {
            // 菜单只是入口收紧，接口本身由 Jdy2SandboxGuard 拦；失败不影响建沙箱
            Log::warning('jdy2.sandbox.menu_restrict_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
    }

    private function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function fail(string $code, string $message, int $status, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
