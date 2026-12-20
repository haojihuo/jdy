<?php

namespace App\Http\Controllers;

use App\Bridge\BridgeException;
use App\Bridge\CompanyClient;
use App\Bridge\Phone;
use App\Bridge\TenantPlanService;
use App\Bridge\TenantResolver;
use App\Models\BridgeDeptMap;
use App\Models\BridgeEvent;
use App\Models\BridgeMemberMap;
use App\Models\BridgeTenant;
use App\Models\BridgeTenantPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 排障接口（X-Internal-Token）：
 *  GET  /admin/diff?company_id=       津点云企业成员 / 部门 与 桥映射 的差异
 *  GET  /admin/events?company_id=&limit=  最近事件
 *  GET  /admin/tenants                绑定列表
 *  GET  /admin/tenant-plans           套餐快照列表（契约 v1.2 TENANT_PLAN）
 *  GET  /internal/tenant-plan?company_id=   单企业绑定 + 套餐 + 锁定状态（网关 overlay 用）
 *  POST /admin/tenants {yh_tenant, company_id}   手工绑定 / 改绑
 *  POST /admin/members/pin {company_id, yh_staff_id, pin}   钉住 / 解钉身份
 */
class AdminController extends Controller
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly TenantResolver $tenants,
        private readonly TenantPlanService $plans,
    ) {}

    /**
     * GET /admin/health  运行开关与密钥是否已配置（只回是 / 否，不回值）。
     * 审计 Z-158：这些原来挂在匿名的 /health 上，等于把「自动建号开没开、哪把密钥没配」告诉任何人。
     */
    public function health(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'service' => config('app.name'),
            'self' => config('bridge.self_code'),
            'peer' => config('bridge.peer_code'),
            'public_prefix' => config('bridge.public_prefix'),
            'configured' => [
                'inbound_secret' => config('bridge.inbound_secret') !== '',
                'outbound_secret' => config('bridge.outbound_secret') !== '',
                'internal_token' => config('bridge.internal_token') !== '',
                'public_base' => (bool) preg_match('#^https?://[^/\s]+#i', (string) config('bridge.public_base')),
                'assertion_secret_separate' => config('bridge.assertion_secret') !== config('bridge.hmac_secret'),
            ],
            'auto_provision' => (bool) config('bridge.auto_provision'),
            'allow_super_admin' => (bool) config('bridge.allow_super_admin'),
            'auto_link_tenant' => (bool) config('bridge.auto_link_tenant'),
            'auto_link_company_ids' => (array) config('bridge.auto_link_company_ids'),
            'sso_require_mapping' => (bool) config('bridge.sso_require_mapping'),
            'sso_allow_privileged' => (bool) config('bridge.sso_allow_privileged'),
            'hmac_nonce_in_canonical' => (bool) config('bridge.hmac.nonce_in_canonical'),
            'plan_missing_lock_days' => (int) config('bridge.plan_missing_lock_days'),
        ]);
    }

    public function tenants(): JsonResponse
    {
        return response()->json(['ok' => true, 'items' => BridgeTenant::query()->orderBy('id')->get()]);
    }

    /** GET /admin/tenant-plans  所有租户的套餐快照（契约 v1.2 §4.5） */
    public function tenantPlans(): JsonResponse
    {
        return response()->json(['ok' => true, 'items' => BridgeTenantPlan::query()->orderBy('company_id')->get()->map(
            fn (BridgeTenantPlan $p) => ['company_id' => (int) $p->company_id, 'yh_tenant' => $p->yh_tenant, 'event_id' => $p->event_id] + $p->toView(),
        )]);
    }

    /**
     * GET /internal/tenant-plan?company_id=   给网关（套餐中心 / 只读守卫）看的：这家企业是否已绑定普惠智巡、套餐快照、是否锁定。
     * 没绑定 → bound=false；绑定了但还没收到 TENANT_PLAN → plan=null，宽限期内 locked=false，
     * 过了宽限期（BRIDGE_PLAN_MISSING_LOCK_DAYS）仍没有快照 → locked=true（审计 Z-097，见 TenantPlanService::lockFor）。
     */
    public function tenantPlan(Request $request): JsonResponse
    {
        $companyId = (int) $request->query('company_id', 0);
        if ($companyId <= 0) {
            return response()->json(['ok' => false, 'code' => 'VALIDATION_FAILED', 'message' => '缺少 company_id'], 422);
        }
        $tenant = $this->tenants->byCompany($companyId);
        if ($tenant === null) {
            return response()->json(['ok' => true, 'company_id' => $companyId, 'bound' => false, 'plan' => null, 'locked' => false]);
        }
        $plan = BridgeTenantPlan::forCompany($companyId);
        $lock = $this->plans->lockFor($tenant, $plan);

        return response()->json([
            'ok' => true,
            'company_id' => $companyId,
            'bound' => true,
            'managed_by' => '普惠智巡',
            'tenant' => [
                'yh_tenant' => $tenant->yh_tenant,
                'partner_name' => $tenant->partner_name,
                'status' => $tenant->status,
                'certification_status' => $tenant->certification_status,
                'linked_by' => $tenant->linked_by,
            ],
            'plan' => $plan?->toView(),
            'locked' => $lock['locked'],
            'lock_reason' => $lock['reason'],
            'lock_message' => $lock['message'],
        ]);
    }

    public function linkTenant(Request $request): JsonResponse
    {
        $data = $request->validate([
            'yh_tenant' => 'required|string|max:64',
            'company_id' => 'required|integer|min:1',
            'status' => 'sometimes|string|in:active,disabled',
        ]);
        $company = $this->company->company((int) $data['company_id']);
        if ($company === null) {
            return response()->json(['ok' => false, 'code' => 'COMPANY_NOT_FOUND', 'message' => '企业不存在'], 404);
        }
        // 审计 Z-027 / Z-096：这个接口经 /bridge-api/ 公网可达、只靠一把静态口令；口令泄露时至少不能把平台企业绑出去
        if ($this->tenants->isPlatformCompany((int) $data['company_id'])) {
            return response()->json(['ok' => false, 'code' => 'COMPANY_NOT_LINKABLE', 'message' => '该企业不允许与外部机构绑定'], 403);
        }
        // 一个租户只能绑一家企业、一家企业只能被一个租户绑：按任一边找到旧行就改绑
        $row = BridgeTenant::query()->where('yh_tenant', $data['yh_tenant'])->first()
            ?? BridgeTenant::query()->where('company_id', (int) $data['company_id'])->first()
            ?? new BridgeTenant;
        $row->fill([
            'yh_tenant' => $data['yh_tenant'],
            'company_id' => (int) $data['company_id'],
            'status' => $data['status'] ?? 'active',
            'operator_user_id' => isset($company['creator_user_id']) ? (int) $company['creator_user_id'] : $row->operator_user_id,
        ])->save();
        Log::notice('bridge.admin_tenant_linked', ['yh_tenant' => $data['yh_tenant'], 'company_id' => (int) $data['company_id'], 'status' => $row->status, 'ip' => $request->ip()]);

        return response()->json(['ok' => true, 'tenant' => $row->fresh()]);
    }

    public function pin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'yh_staff_id' => 'required|string|max:64',
            'pin' => 'required|boolean',
        ]);
        $n = BridgeMemberMap::query()->where('company_id', (int) $data['company_id'])->where('yh_staff_id', $data['yh_staff_id'])
            ->update(['pin_identity' => (bool) $data['pin']]);

        return response()->json(['ok' => true, 'updated' => $n]);
    }

    /**
     * GET /admin/members/pending?company_id=   等人工确认的成员关联（复核 R2-04）。
     */
    public function pendingMembers(Request $request): JsonResponse
    {
        $q = BridgeMemberMap::query()->where('status', 'pending')->orderBy('id');
        if ($request->filled('company_id')) {
            $q->where('company_id', (int) $request->query('company_id'));
        }

        return response()->json(['ok' => true, 'items' => $q->limit(500)->get()->map(fn (BridgeMemberMap $m) => [
            'company_id' => (int) $m->company_id, 'yh_staff_id' => $m->yh_staff_id, 'yh_user_id' => $m->yh_user_id,
            'phone' => Phone::mask($m->phone), 'display_name' => $m->display_name, 'yh_level' => $m->yh_level,
            'jdy_user_id' => $m->jdy_user_id, 'updated_at' => $m->updated_at?->toDateTimeString(),
        ])]);
    }

    /**
     * POST /admin/members/map {company_id, yh_staff_id, jdy_user_id}   人工确认 / 改指一条成员关联（复核 R2-04）。
     *
     * 事件不能把映射指到企业已有的管理员、别人已有的平台账号，也不能把已有映射改指到另一个账号；这些都要人在这里确认。
     * 只认「这个账号现在就是本企业成员」：确认不会顺带把人拉进企业。确认之后 SSO 的其它闸（超管 / 创建者不可直登）照常生效。
     */
    public function mapMember(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'yh_staff_id' => 'required|string|max:64',
            'jdy_user_id' => 'required|integer|min:1',
        ]);
        $companyId = (int) $data['company_id'];
        $userId = (int) $data['jdy_user_id'];
        if ($this->tenants->byCompany($companyId) === null) {
            return response()->json(['ok' => false, 'code' => 'TENANT_NOT_LINKED', 'message' => '该企业没有绑定机构'], 404);
        }
        try {
            $profile = $this->company->findMemberByUserId($companyId, $userId);
        } catch (BridgeException $e) {
            return response()->json($e->toArray(), $e->status);
        }
        if ($profile === null) {
            return response()->json(['ok' => false, 'code' => 'NOT_MEMBER', 'message' => '该账号不是本企业成员，先在津点云把他加入企业'], 409);
        }
        $taken = BridgeMemberMap::query()->where('company_id', $companyId)->where('jdy_user_id', $userId)
            ->where('yh_staff_id', '!=', $data['yh_staff_id'])->whereIn('status', ['active', 'pending'])->exists();
        if ($taken) {
            return response()->json(['ok' => false, 'code' => 'USER_ALREADY_MAPPED', 'message' => '该账号已关联另一份成员档案'], 409);
        }
        $map = BridgeMemberMap::query()->firstOrNew(['company_id' => $companyId, 'yh_staff_id' => $data['yh_staff_id']]);
        $before = ['jdy_user_id' => $map->jdy_user_id, 'status' => $map->status];
        // jdy_iam_id 清掉：下一次组织同步会按新账号重新找到企业成员记录
        $map->fill(['jdy_user_id' => $userId, 'jdy_iam_id' => null, 'status' => 'active', 'identity' => (string) ($profile['permission_level'] ?? '') ?: null, 'last_synced_at' => now()])->save();
        Log::notice('bridge.admin_member_mapped', ['company_id' => $companyId, 'yh_staff_id' => $data['yh_staff_id'], 'jdy_user_id' => $userId, 'before' => $before, 'ip' => $request->ip()]);

        return response()->json(['ok' => true, 'map' => ['company_id' => $companyId, 'yh_staff_id' => $map->yh_staff_id, 'jdy_user_id' => $userId, 'status' => 'active']]);
    }

    public function events(Request $request): JsonResponse
    {
        $q = BridgeEvent::query()->orderByDesc('id')->limit(min(200, max(1, (int) $request->query('limit', 50))));
        if ($request->filled('company_id')) {
            $q->where('company_id', (int) $request->query('company_id'));
        }

        return response()->json(['ok' => true, 'items' => $q->get()]);
    }

    public function diff(Request $request): JsonResponse
    {
        $companyId = (int) $request->query('company_id', 0);
        if ($companyId <= 0) {
            return response()->json(['ok' => false, 'code' => 'VALIDATION_FAILED', 'message' => '缺少 company_id'], 422);
        }
        $tenant = $this->tenants->byCompany($companyId);
        try {
            $members = $this->company->allMembers($companyId);
            $depts = CompanyClient::flattenDepts($this->company->deptTree($companyId));
        } catch (BridgeException $e) {
            return response()->json($e->toArray(), $e->status);
        }
        $memberMaps = BridgeMemberMap::query()->where('company_id', $companyId)->get();
        $deptMaps = BridgeDeptMap::query()->where('company_id', $companyId)->get();

        $mappedUserIds = $memberMaps->where('status', 'active')->pluck('jdy_user_id')->filter()->map(fn ($v) => (int) $v)->all();
        $jdyUserIds = array_map(static fn (array $m): int => (int) $m['user_id'], $members);

        $onlyInJdy = array_values(array_filter($members, static fn (array $m): bool => ! in_array((int) $m['user_id'], $mappedUserIds, true)));
        $onlyInMap = $memberMaps->where('status', 'active')->filter(fn (BridgeMemberMap $m) => ! in_array((int) $m->jdy_user_id, $jdyUserIds, true))->values();

        $identityDrift = [];
        foreach ($members as $m) {
            $map = $memberMaps->firstWhere('jdy_user_id', (int) $m['user_id']);
            if ($map !== null && $map->identity !== null && $map->identity !== ($m['permission_level'] ?? null)) {
                $identityDrift[] = ['yh_staff_id' => $map->yh_staff_id, 'phone' => Phone::mask($m['mobile'] ?? null), 'bridge' => $map->identity, 'jdy' => $m['permission_level'], 'pinned' => $map->pin_identity];
            }
        }
        $deptOnlyInMap = $deptMaps->filter(fn (BridgeDeptMap $d) => ! isset($depts[(int) $d->jdy_dept_id]))->values();
        $mappedDeptIds = $deptMaps->pluck('jdy_dept_id')->map(fn ($v) => (int) $v)->all();
        $deptOnlyInJdy = array_values(array_filter($depts, static fn (array $d): bool => $d['parent_id'] !== null && ! in_array((int) $d['id'], $mappedDeptIds, true)));

        return response()->json([
            'ok' => true,
            'company_id' => $companyId,
            'tenant' => $tenant,
            'summary' => [
                'jdy_members' => count($members), 'mapped_members' => count($mappedUserIds),
                'jdy_depts' => count($depts), 'mapped_depts' => $deptMaps->count(),
            ],
            'members_only_in_jdy' => array_map(static fn (array $m): array => [
                'iam_id' => $m['id'], 'user_id' => $m['user_id'], 'display_name' => $m['display_name'], 'phone' => Phone::mask($m['mobile'] ?? null), 'permission_level' => $m['permission_level'], 'is_creator' => $m['is_creator'] ?? false,
            ], $onlyInJdy),
            'members_only_in_bridge' => $onlyInMap->map(fn (BridgeMemberMap $m) => ['yh_staff_id' => $m->yh_staff_id, 'phone' => Phone::mask($m->phone), 'jdy_user_id' => $m->jdy_user_id, 'status' => $m->status]),
            'identity_drift' => $identityDrift,
            'depts_only_in_jdy' => array_map(static fn (array $d): array => ['id' => $d['id'], 'name' => $d['name'], 'parent_id' => $d['parent_id']], $deptOnlyInJdy),
            'depts_only_in_bridge' => $deptOnlyInMap,
        ]);
    }
}
