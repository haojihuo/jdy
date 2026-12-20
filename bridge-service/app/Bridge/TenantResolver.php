<?php

namespace App\Bridge;

use App\Models\BridgeTenant;

/**
 * 普惠智巡 tenant（绑定里的 external_tenant_id，= company_id 字符串）→ 津点云企业。
 * bridge_tenant 没记录时：把 tenant 当作 company_id 数字，向 company-service 核实企业存在后自动落表（可关）。
 * 顺带解析调 company-service 写接口要用的 X-User-Id（企业创建者，没有就取第一个超管）与根部门 id。
 */
final class TenantResolver
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly bool $autoLink,
        /** @var list<int> 自动绑定白名单（审计 Z-027）：开关打开时也只认这些企业 id，空 = 一个都不认 */
        private readonly array $autoLinkCompanyIds = [],
        /** @var list<int> 平台企业 id：任何路径都不允许绑给外部机构 */
        private readonly array $platformCompanyIds = [],
    ) {}

    public function isPlatformCompany(int $companyId): bool
    {
        return in_array($companyId, $this->platformCompanyIds, true);
    }

    /**
     * 所有落 bridge_tenant 的路径（自动绑定 / match / bind / provision 恢复 / 手工绑定）共用的闸：平台企业不能绑。
     * 平台企业的超管能管全平台的套餐和企业，把它绑给外部机构等于把平台交给对端。
     *
     * @throws BridgeException
     */
    public function assertLinkable(int $companyId): void
    {
        if ($this->isPlatformCompany($companyId)) {
            throw new BridgeException('COMPANY_NOT_LINKABLE', '该企业不允许与外部机构绑定', 403);
        }
    }

    /** @throws BridgeException */
    public function resolve(string $yhTenant, ?string $partnerId = null, ?array $roleMap = null): BridgeTenant
    {
        $yhTenant = trim($yhTenant);
        if ($yhTenant === '') {
            throw new BridgeException('TENANT_MISSING', '凭证 / 报文里没有租户标识', 422);
        }
        $row = BridgeTenant::query()->where('yh_tenant', $yhTenant)->first();
        if ($row === null) {
            if (! $this->autoLink || ! ctype_digit($yhTenant)) {
                throw new BridgeException('TENANT_NOT_LINKED', "租户 {$yhTenant} 尚未绑定津点云企业", 404);
            }
            $companyId = (int) $yhTenant;
            // 审计 Z-027：自动绑定只是测试期兜底。平台企业和白名单以外的企业一律当作「未绑定」，
            // 回同一个错误码，不让调用方借此探测哪些企业 id 存在
            if ($this->isPlatformCompany($companyId) || ! in_array($companyId, $this->autoLinkCompanyIds, true)) {
                throw new BridgeException('TENANT_NOT_LINKED', "租户 {$yhTenant} 尚未绑定津点云企业", 404);
            }
            $company = $this->company->company($companyId);
            if ($company === null) {
                throw new BridgeException('COMPANY_NOT_FOUND', "津点云里没有 id={$companyId} 的企业", 404);
            }
            if (BridgeTenant::query()->where('company_id', $companyId)->exists()) {
                throw new BridgeException('COMPANY_ALREADY_LINKED', "企业 {$companyId} 已绑定了别的租户", 409);
            }
            $row = BridgeTenant::query()->create([
                'yh_tenant' => $yhTenant,
                'company_id' => $companyId,
                'yh_partner_id' => $partnerId,
                'role_map_json' => $roleMap,
                'operator_user_id' => isset($company['creator_user_id']) ? (int) $company['creator_user_id'] : null,
                'status' => 'active',
            ]);
        }
        if ($row->status !== 'active') {
            throw new BridgeException('TENANT_DISABLED', '该租户的桥接已停用', 403);
        }
        $dirty = false;
        if ($partnerId !== null && $partnerId !== '' && $row->yh_partner_id !== $partnerId) {
            $row->yh_partner_id = $partnerId;
            $dirty = true;
        }
        if ($roleMap !== null && $roleMap !== [] && $row->role_map_json !== $roleMap) {
            $row->role_map_json = $roleMap;
            $dirty = true;
        }
        if ($dirty) {
            $row->save();
        }

        return $row;
    }

    public function byCompany(int $companyId): ?BridgeTenant
    {
        return BridgeTenant::query()->where('company_id', $companyId)->first();
    }

    /**
     * 调 company-service 写接口用的操作者 id：bridge_tenant 缓存 → 企业 creator_user_id → 第一个 super_admin。
     *
     * @throws BridgeException
     */
    public function operatorId(BridgeTenant $tenant): int
    {
        if ($tenant->operator_user_id > 0) {
            return (int) $tenant->operator_user_id;
        }
        $companyId = (int) $tenant->company_id;
        $company = $this->company->company($companyId);
        $op = isset($company['creator_user_id']) ? (int) $company['creator_user_id'] : 0;
        if ($op <= 0) {
            $res = $this->company->members($companyId, ['permission_level' => 'super_admin', 'page' => 1, 'page_size' => 1]);
            $op = isset($res['items'][0]['user_id']) ? (int) $res['items'][0]['user_id'] : 0;
        }
        if ($op <= 0) {
            throw new BridgeException('OPERATOR_NOT_FOUND', "企业 {$companyId} 没有可用的操作者（没有创建者也没有超管）", 409);
        }
        $tenant->operator_user_id = $op;
        $tenant->save();

        return $op;
    }

    /**
     * 企业根部门 id（parent_id 为空的那个；上游保证只有一个）。
     *
     * @param  array<int, array<string, mixed>>|null  $flat  已拍平的部门树（省一次请求）
     *
     * @throws BridgeException
     */
    public function rootDeptId(BridgeTenant $tenant, ?array $flat = null): int
    {
        $companyId = (int) $tenant->company_id;
        $flat ??= CompanyClient::flattenDepts($this->company->deptTree($companyId));
        foreach ($flat as $d) {
            if (($d['parent_id'] ?? null) === null) {
                $root = (int) $d['id'];
                if ($tenant->root_dept_id !== $root) {
                    $tenant->root_dept_id = $root;
                    $tenant->save();
                }

                return $root;
            }
        }
        if ($tenant->root_dept_id > 0) {
            return (int) $tenant->root_dept_id;
        }
        throw new BridgeException('ROOT_DEPT_NOT_FOUND', "企业 {$companyId} 没有根部门", 409);
    }
}
