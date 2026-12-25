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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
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
    /** 建库标成「正在建」多久以内，就当它真的还在建，不拆（锁默认 60 秒自己松开，拿到锁不等于建完了） */
    private const BUILDING_MINUTES = 10;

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
        $row = $this->current((int) $in['delegation_id']) ?? $this->register($origin, $in);
        if ($row->status === SandboxCompanies::DESTROYING) {
            return $this->fail('STATE_CONFLICT', '这张委托单的沙箱正在拆除，拆完再建', 409);
        }
        if ((int) $row->parent_company_id !== (int) $origin->id) {
            return $this->fail('STATE_CONFLICT', '这张委托单已有沙箱，且属于别的企业', 409);
        }
        $company = Company::query()->findOrFail((int) $row->company_id);

        // 登记是 ready、企业主表却不是：建好以后又被标成失败了，也要重新走一遍，不能直接回成功
        if ($row->status !== 'ready' || $company->provision_status !== 'ready') {
            $r = $provision->provision($company);
            if (($r['status'] ?? '') !== 'ready') {
                // 建库这段时间里别人可能已经开始拆、拆完了，或者另一次申请已经建好：只改还没结果的，不能盖掉。别人正在建的（creating）也不算失败
                if (($r['status'] ?? '') !== 'creating') {
                    DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->whereNull('destroyed_at')->whereIn('status', ['creating', 'failed'])->update(['status' => 'failed', 'error' => mb_substr((string) ($r['error'] ?? $r['message'] ?? ''), 0, 1000), 'updated_at' => now()]);
                }

                return $this->fail('SANDBOX_PROVISION_FAILED', '沙箱企业的租户库没有建成：'.($r['message'] ?? ''), 409, ['company_id' => (int) $company->id, 'status' => $r['status'] ?? null]);
            }
            $this->restrictMenus((int) $company->id);
            DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->whereNull('destroyed_at')->where('status', '!=', SandboxCompanies::DESTROYING)
                ->update(['status' => 'ready', 'error' => null, 'updated_at' => now()]);
            // 不看改了几行（两次申请同一秒写同样的内容，也会算 0 行），重新读一次
            $now = DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->first();
            if ($now === null || $now->destroyed_at !== null || $now->status !== 'ready') {
                return $this->fail('STATE_CONFLICT', '这张委托单的沙箱正在拆除或已经拆掉，拆完再建', 409);
            }
        }

        return $this->ok(['sandbox_company_id' => (int) $company->id, 'name' => (string) $company->name, 'status' => 'ready', 'mysql_database' => (string) $company->mysql_database]);
    }

    /** 这张委托单现在用着的那一间；已拆的不算 */
    private function current(int $delegationId): ?object
    {
        return DB::table(SandboxCompanies::TABLE)->where('delegation_id', $delegationId)->whereNull('destroyed_at')->orderByDesc('id')->first();
    }

    /** 新登记一间。同一张单两个人同时第一次来：先锁原企业那一行，再查一次，后到的用先到的那间 */
    private function register(Company $origin, array $in): object
    {
        $no = (string) ($in['delegation_no'] ?? '');
        $row = DB::transaction(function () use ($origin, $in, $no): object {
            Company::query()->whereKey($origin->id)->lockForUpdate()->first();
            if (($had = $this->current((int) $in['delegation_id'])) !== null) {
                return $had;
            }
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

            return $this->current((int) $in['delegation_id']);
        });
        SandboxCompanies::forget((int) $row->company_id);

        return $row;
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $id)->first();
        if ($row === null) {
            // 不是沙箱：绝不删库
            return $this->fail('NOT_A_SANDBOX', '这家企业不是沙箱，拒绝销毁', 404);
        }
        if (! SandboxCompanies::matches($id, (int) $row->delegation_id)) {
            // 登记被改过，或者登记指着一家真企业：绝不删库
            Log::critical('jdy2.sandbox.registry_mismatch', ['company_id' => $id, 'delegation_id' => $row->delegation_id]);

            return $this->fail('SANDBOX_REGISTRY_MISMATCH', '登记的企业和企业主表对不上，拒绝销毁', 409);
        }
        $db = app(TenantConnectionManager::class)->tenantMysqlDatabaseName($id);
        $expected = (string) config('tenant.db_prefix', 'company_').$id;
        if ($db !== $expected || preg_match('/^[A-Za-z0-9_]+_\d+$/', $db) !== 1) {
            return $this->fail('NOT_A_SANDBOX', '租户库名不符合预期，拒绝销毁', 409);
        }
        // 已登记拆掉的：默认只报告库是不是还在；明确带 redrop=1 才在锁里再删一次（给试用间的每小时反查用）
        $redrop = $request->boolean('redrop');
        if ($row->destroyed_at !== null && ! $redrop) {
            return $this->ok(['sandbox_company_id' => $id, 'destroyed_at' => (string) $row->destroyed_at, 'replayed' => true, 'remaining' => $this->remainingOrNull($db)]);
        }
        // 和建库用同一把锁：建到一半不拆，拆到一半不建
        $lock = Cache::lock("tenant:provision:{$id}", 300);
        if (! $lock->get()) {
            return $this->fail('SANDBOX_BUILDING', '沙箱还在建，请稍后再拆', 409);
        }
        try {
            return $this->destroyLocked($id, $db, $redrop);
        } finally {
            $lock->release();
        }
    }

    private function destroyLocked(int $id, string $db, bool $redrop): JsonResponse
    {
        // 拿到锁以后重新读：等锁期间状态可能变了
        $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $id)->first();
        if ($row->destroyed_at !== null && (! $redrop || $this->remainingOrNull($db) === [])) {
            return $this->ok(['sandbox_company_id' => $id, 'destroyed_at' => (string) $row->destroyed_at, 'replayed' => true, 'remaining' => $this->remainingOrNull($db)]);
        }
        $company = Company::query()->find($id);
        if ($company !== null && $company->provision_status === 'creating' && $company->updated_at !== null
            && $company->updated_at->gt(now()->subMinutes(self::BUILDING_MINUTES))) {
            return $this->fail('SANDBOX_BUILDING', '沙箱还在建，请稍后再拆', 409);
        }
        // 先写「正在拆」：从这一刻起，建库入口不会再给它建库
        if ($row->destroyed_at === null) {
            DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->update(['status' => SandboxCompanies::DESTROYING, 'updated_at' => now()]);
        }
        try {
            $dbs = app(SandboxDatabases::class);
            $dbs->drop($db);
            // 回查库真的没了，才往下登记「已拆」
            if (($left = $dbs->remaining($db)) !== []) {
                throw new RuntimeException('拆完回查，库还在：'.implode('、', $left));
            }
        } catch (Throwable $e) {
            Log::error('jdy2.sandbox.destroy_failed', ['company_id' => $id, 'error' => $e->getMessage()]);
            DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->update(['error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);

            return $this->fail('SANDBOX_DESTROY_FAILED', '销毁沙箱租户库失败，可重试', 502);
        }
        $now = now();
        $at = $row->destroyed_at ?? $now;   // 补删时保留第一次的拆除时间
        // 登记和企业主表一起写成，或者都不写；没写成时状态还是「正在拆」，再拆一次就能接着写
        DB::transaction(static function () use ($row, $id, $at, $now): void {
            DB::table(SandboxCompanies::TABLE)->where('id', $row->id)->update(['status' => 'destroyed', 'destroyed_at' => $at, 'error' => null, 'updated_at' => $now]);
            Company::query()->where('id', $id)->update(['status' => 'cancelled', 'provision_status' => 'failed', 'provision_error' => 'jdy2 sandbox destroyed', 'updated_at' => $now]);
        });
        SandboxCompanies::forget($id);
        Log::info('jdy2.sandbox.destroyed', ['company_id' => $id, 'delegation_id' => $row->delegation_id]);

        return $this->ok(['sandbox_company_id' => $id, 'destroyed_at' => Carbon::parse($at)->toIso8601String(), 'replayed' => false]);
    }

    /** @return list<string>|null null = 查不了 */
    private function remainingOrNull(string $db): ?array
    {
        try {
            return app(SandboxDatabases::class)->remaining($db);
        } catch (Throwable) {
            return null;
        }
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
