<?php

namespace App\Bridge;

use App\Models\BridgeTenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * 《对接契约 v1.1》§4b 机构自助开通：match / search / bind / provision 的业务逻辑。
 *
 * 身份核验规则（§4b.1，固定）：
 *   名称相同（忽略首尾空白与全半角差异）且 ① ownerPhone 在该企业是超管 / 管理员，或 ② creditCode 非空且 == 该企业已认证的统一社会信用代码。
 * match 只在规则成立且唯一时返回 matched；search 对每条候选算 bindable；bind 再算一次（不信任对方的判断）。
 *
 * 企业 id 对外用字符串（契约示例 "c-1001"，我们直接用数字字符串），bind 时数字 / 字符串都接受。
 */
final class TenantOnboarding
{
    public const VERIFIED_OWNER_PHONE = 'OWNER_PHONE';

    public const VERIFIED_CREDIT_CODE = 'CREDIT_CODE';

    public function __construct(
        private readonly CompanyClient $company,
        private readonly UsersClient $users,
        private readonly RoleMapper $roles,
        private readonly TenantResolver $tenants,
        private readonly string $internalToken,
        private readonly ?int $provisionPlanId,
        private readonly string $provisionCodePrefix,
    ) {}

    // ------------------------------------------------------------------ match

    /**
     * @return array<string, mixed> 契约响应体（matched / candidates / company / verifiedBy）
     *
     * @throws BridgeException TENANT_ALREADY_BOUND(409)
     */
    public function match(string $tenant, string $partnerName, ?string $creditCode, ?string $ownerPhone, ?array $roleMap = null): array
    {
        $this->assertTenantFree($tenant);
        $candidates = $this->company->searchCompanies(['name' => $partnerName, 'limit' => 50], $this->internalToken);
        $passed = [];
        $sameName = 0;
        foreach ($candidates as $c) {
            if (! self::isUsable($c)) {
                continue;
            }
            $sameName++;
            if ($this->boundTenantOf((int) $c['id']) !== null) {
                continue; // 已被别的机构关联
            }
            $check = $this->verify($c, $partnerName, $creditCode, $ownerPhone);
            if ($check['ok']) {
                $passed[] = ['company' => $c, 'by' => $check['by']];
            }
        }
        if (count($passed) !== 1) {
            return ['matched' => false, 'candidates' => $sameName];
        }
        $hit = $passed[0];
        $row = $this->link($tenant, (int) $hit['company']['id'], 'match', $partnerName, $hit['by'] === self::VERIFIED_CREDIT_CODE ? $creditCode : null, null, $roleMap);
        $this->ensureOwnerAdmin($row, $ownerPhone, '');

        return ['matched' => true, 'company' => self::publicCompany($hit['company']), 'verifiedBy' => $hit['by']];
    }

    // ------------------------------------------------------------------ search

    /** @return array{list: list<array<string, mixed>>} */
    public function search(string $tenant, string $keyword, string $partnerName, ?string $creditCode, ?string $ownerPhone, int $limit): array
    {
        $limit = max(1, min(20, $limit));
        $kw = trim($keyword) !== '' ? trim($keyword) : trim($partnerName);
        $query = trim($keyword) !== '' ? ['keyword' => $kw, 'limit' => $limit] : ['name' => $kw, 'limit' => $limit];
        $candidates = $this->company->searchCompanies($query, $this->internalToken);
        $list = [];
        foreach ($candidates as $c) {
            if (! self::isUsable($c)) {
                continue;
            }
            $companyId = (int) $c['id'];
            $bound = $this->boundTenantOf($companyId);
            $owner = $this->ownerOf($companyId);
            $row = self::publicCompany($c) + [
                'ownerPhoneMasked' => Phone::mask($owner['mobile'] ?? null),
                'memberCount' => $owner['total'],
            ];
            if ($bound !== null && $bound->yh_tenant !== $tenant) {
                $row += ['bindable' => false, 'reason' => 'ALREADY_BOUND'];
            } elseif ($bound !== null) {
                $row += ['bindable' => true, 'reason' => 'ALREADY_BOUND_TO_YOU'];
            } else {
                $check = $this->verify($c, $partnerName, $creditCode, $ownerPhone);
                $row += ['bindable' => $check['ok'], 'reason' => $check['ok'] ? '' : 'IDENTITY_MISMATCH'];
            }
            $list[] = $row;
            if (count($list) >= $limit) {
                break;
            }
        }

        return ['list' => $list];
    }

    // ------------------------------------------------------------------ bind

    /**
     * @return array{companyId: string, name: string}
     *
     * @throws BridgeException COMPANY_NOT_FOUND(404) / IDENTITY_MISMATCH / TENANT_ALREADY_BOUND / COMPANY_ALREADY_BOUND(409)
     */
    public function bind(string $tenant, string $companyIdRaw, string $partnerName, ?string $creditCode, ?string $ownerPhone, ?string $operatorPhone, ?array $roleMap = null): array
    {
        $companyId = (int) preg_replace('/\D+/', '', $companyIdRaw);
        if ($companyId <= 0) {
            throw new BridgeException('COMPANY_NOT_FOUND', '企业不存在', 404);
        }
        $existing = BridgeTenant::query()->where('yh_tenant', $tenant)->first();
        if ($existing !== null && (int) $existing->company_id === $companyId) {
            // 幂等：同一 tenant + 同一 companyId
            $c = $this->company->company($companyId);

            return ['companyId' => (string) $companyId, 'name' => (string) ($c['name'] ?? $existing->partner_name ?? '')];
        }
        if ($existing !== null) {
            throw $this->alreadyBound($existing);
        }
        $found = $this->company->searchCompanies(['id' => $companyId], $this->internalToken);
        $c = $found[0] ?? null;
        if ($c === null || ! self::isUsable($c)) {
            throw new BridgeException('COMPANY_NOT_FOUND', '企业不存在或已停用', 404);
        }
        $bound = $this->boundTenantOf($companyId);
        if ($bound !== null) {
            throw new BridgeException('COMPANY_ALREADY_BOUND', '该企业已被其他机构关联', 409);
        }
        $check = $this->verify($c, $partnerName, $creditCode, $ownerPhone);
        if (! $check['ok']) {
            throw new BridgeException('IDENTITY_MISMATCH', $check['reason'], 409);
        }
        $row = $this->link($tenant, $companyId, 'bind', $partnerName, $check['by'] === self::VERIFIED_CREDIT_CODE ? $creditCode : null, $operatorPhone, $roleMap);
        $this->ensureOwnerAdmin($row, $ownerPhone, '');

        return ['companyId' => (string) $companyId, 'name' => (string) $c['name']];
    }

    // ------------------------------------------------------------------ provision

    /**
     * @param  array{phone: ?string, name: string}  $owner
     * @return array{companyId: string, accountCreated: bool, companyCreated: bool}
     *
     * @throws BridgeException TENANT_ALREADY_BOUND(409) / VALIDATION(400) / 上游错误
     */
    public function provision(string $tenant, string $partnerName, array $owner, ?string $operatorPhone, ?array $roleMap = null): array
    {
        $this->assertTenantFree($tenant);
        $ownerPhone = Phone::normalize($owner['phone'] ?? null);
        if ($ownerPhone === null) {
            throw new BridgeException('VALIDATION', 'owner.phone 必须是 11 位大陆手机号', 400);
        }
        $ownerName = trim((string) ($owner['name'] ?? '')) ?: Phone::mask($ownerPhone);
        $code = $this->companyCode($tenant);

        try {
            $res = $this->users->provisionEnterprise($ownerPhone, $ownerName, trim($partnerName), $code, $this->provisionPlanId);
            $companyId = (int) $res['company_id'];
            $accountCreated = (bool) ($res['account_created'] ?? false);
            $companyCreated = true;
        } catch (BridgeException $e) {
            if ($e->status !== 409) {
                throw $e;
            }
            // 企业编码已存在：多半是上次 provision 建好企业但没来得及落映射 → 找回那家企业接着绑（幂等恢复）
            $found = $this->company->searchCompanies(['keyword' => $code, 'limit' => 5], $this->internalToken);
            $hit = null;
            foreach ($found as $c) {
                if (strcasecmp((string) ($c['code'] ?? ''), $code) === 0) {
                    $hit = $c;
                    break;
                }
            }
            if ($hit === null || $this->boundTenantOf((int) $hit['id']) !== null) {
                throw $e;
            }
            Log::warning('bridge.provision_recovered', ['tenant' => $tenant, 'company_id' => (int) $hit['id']]);
            $companyId = (int) $hit['id'];
            $accountCreated = false;
            $companyCreated = false;
        }

        $row = $this->link($tenant, $companyId, 'provision', $partnerName, null, $operatorPhone, $roleMap);
        if (isset($res['user_id']) && (int) $res['user_id'] > 0 && ! ($row->operator_user_id > 0)) {
            $row->operator_user_id = (int) $res['user_id'];
            $row->save();
        }
        Log::info('bridge.provision_ok', ['tenant' => $tenant, 'company_id' => $companyId, 'account_created' => $accountCreated, 'company_created' => $companyCreated]);

        return ['companyId' => (string) $companyId, 'accountCreated' => $accountCreated, 'companyCreated' => $companyCreated];
    }

    // ------------------------------------------------------------------ 核验

    /**
     * §4b.1 身份核验。
     *
     * @param  array<string, mixed>  $c  searchCompanies 的一条
     * @return array{ok: bool, by: ?string, reason: string}
     */
    public function verify(array $c, string $partnerName, ?string $creditCode, ?string $ownerPhone): array
    {
        if (self::normalizeName((string) ($c['name'] ?? '')) !== self::normalizeName($partnerName)) {
            return ['ok' => false, 'by' => null, 'reason' => '企业名称与本机构名称不一致'];
        }
        $phone = Phone::normalize($ownerPhone);
        if ($phone !== null) {
            try {
                $member = $this->company->findMemberByMobile((int) $c['id'], $phone);
            } catch (BridgeException $e) {
                if ($e->status >= 500) {
                    throw $e;
                }
                $member = null;
            }
            if ($member !== null
                && in_array((string) ($member['permission_level'] ?? ''), ['super_admin', 'admin'], true)
                && (($member['member_status'] ?? 'active') === 'active')) {
                return ['ok' => true, 'by' => self::VERIFIED_OWNER_PHONE, 'reason' => ''];
            }
        }
        $credit = strtoupper(trim((string) $creditCode));
        if ($credit !== '' && ! empty($c['certified']) && strtoupper(trim((string) ($c['credit_code'] ?? ''))) === $credit) {
            return ['ok' => true, 'by' => self::VERIFIED_CREDIT_CODE, 'reason' => ''];
        }

        return ['ok' => false, 'by' => null, 'reason' => '该企业的管理员手机号与本机构负责人不一致'];
    }

    /** 忽略首尾空白、所有空白、全半角差异后的比较键（与 company-service overlay 的 BridgeCompanyController::normalizeName 同算法） */
    public static function normalizeName(string $name): string
    {
        $s = trim($name);
        $s = mb_convert_kana($s, 'as', 'UTF-8');
        $s = strtr($s, ['（' => '(', '）' => ')', '，' => ',', '。' => '.', '：' => ':', '；' => ';', '－' => '-', '—' => '-', '・' => '.', '／' => '/']);
        $s = preg_replace('/\s+/u', '', $s) ?? $s;

        return mb_strtolower($s, 'UTF-8');
    }

    // ------------------------------------------------------------------ 内部

    private function assertTenantFree(string $tenant): void
    {
        $existing = BridgeTenant::query()->where('yh_tenant', $tenant)->first();
        if ($existing !== null) {
            throw $this->alreadyBound($existing);
        }
    }

    private function alreadyBound(BridgeTenant $existing): BridgeException
    {
        $c = null;
        try {
            $c = $this->company->company((int) $existing->company_id);
        } catch (BridgeException) {
        }

        return new BridgeException('TENANT_ALREADY_BOUND', '该机构已关联其他企业', 409, [
            'company' => ['id' => (string) $existing->company_id, 'name' => (string) ($c['name'] ?? $existing->partner_name ?? '')],
        ]);
    }

    private function boundTenantOf(int $companyId): ?BridgeTenant
    {
        return BridgeTenant::query()->where('company_id', $companyId)->first();
    }

    /** @param array<string, mixed> $c */
    private static function isUsable(array $c): bool
    {
        return isset($c['id']) && (int) $c['id'] > 0 && (string) ($c['status'] ?? 'active') === 'active';
    }

    /** @param array<string, mixed> $c */
    private static function publicCompany(array $c): array
    {
        return ['id' => (string) $c['id'], 'name' => (string) ($c['name'] ?? ''), 'certified' => (bool) ($c['certified'] ?? false)];
    }

    /**
     * 企业的超管手机号（第一个 super_admin）与成员总数；查不到不报错。
     *
     * @return array{mobile: ?string, total: int}
     */
    private function ownerOf(int $companyId): array
    {
        try {
            $res = $this->company->members($companyId, ['permission_level' => 'super_admin', 'page' => 1, 'page_size' => 1]);
            $mobile = isset($res['items'][0]['mobile']) ? (string) $res['items'][0]['mobile'] : null;
            $all = $this->company->members($companyId, ['page' => 1, 'page_size' => 1]);

            return ['mobile' => $mobile, 'total' => (int) ($all['total'] ?? 0)];
        } catch (BridgeException $e) {
            if ($e->status >= 500) {
                throw $e;
            }

            return ['mobile' => null, 'total' => 0];
        }
    }

    /** 落 bridge_tenant（唯一键兜底并发） */
    private function link(string $tenant, int $companyId, string $by, string $partnerName, ?string $creditCode, ?string $operatorPhone, ?array $roleMap): BridgeTenant
    {
        // 审计 Z-027：match / bind / provision 恢复都从这里落表，平台企业一律不绑
        $this->tenants->assertLinkable($companyId);
        $company = $this->company->company($companyId);
        try {
            $row = BridgeTenant::query()->create([
                'yh_tenant' => mb_substr($tenant, 0, 64),
                'company_id' => $companyId,
                'yh_partner_id' => mb_substr($tenant, 0, 64),
                'partner_name' => mb_substr(trim($partnerName), 0, 128) ?: null,
                'credit_code' => $creditCode !== null && trim($creditCode) !== '' ? mb_substr(strtoupper(trim($creditCode)), 0, 32) : null,
                'role_map_json' => $roleMap,
                'operator_user_id' => isset($company['creator_user_id']) ? (int) $company['creator_user_id'] : null,
                'status' => 'active',
                'linked_by' => $by,
                'linked_by_phone' => Phone::normalize($operatorPhone),
            ]);
        } catch (QueryException) {
            $again = BridgeTenant::query()->where('yh_tenant', $tenant)->first();
            if ($again !== null && (int) $again->company_id === $companyId) {
                return $again;
            }
            throw $again !== null ? $this->alreadyBound($again) : new BridgeException('COMPANY_ALREADY_BOUND', '该企业已被其他机构关联', 409);
        }
        Log::info('bridge.tenant_linked', ['tenant' => $tenant, 'company_id' => $companyId, 'by' => $by]);

        return $row;
    }

    /** §4b bind：成功后把 ownerPhone 对应账号设为（或保持）该企业管理员。尽力而为，失败只记日志。 */
    private function ensureOwnerAdmin(BridgeTenant $tenant, ?string $ownerPhone, string $ownerName): void
    {
        $phone = Phone::normalize($ownerPhone);
        if ($phone === null) {
            return;
        }
        $companyId = (int) $tenant->company_id;
        try {
            $member = $this->company->findMemberByMobile($companyId, $phone);
            $target = $this->roles->map('OWNER', is_array($tenant->role_map_json) ? $tenant->role_map_json : null);
            $operator = $this->tenants->operatorId($tenant);
            if ($member === null) {
                // 用信用代码核验通过、负责人还不是企业成员：按 OWNER 身份建号入企业（放根部门），后续 RECONCILE 再对齐姓名 / 部门
                $this->company->createMember($companyId, $operator, [
                    'mobile' => $phone, 'display_name' => mb_substr(trim($ownerName) !== '' ? trim($ownerName) : Phone::mask($phone), 0, 64),
                    'permission_level' => $target, 'dept_id' => $this->tenants->rootDeptId($tenant),
                ]);

                return;
            }
            $current = (string) ($member['permission_level'] ?? '');
            if (in_array($current, ['super_admin', 'admin'], true) || ! empty($member['is_creator'])) {
                return;
            }
            $this->company->updateMember($companyId, $operator, (int) $member['id'], ['permission_level' => $target]);
        } catch (BridgeException $e) {
            Log::warning('bridge.ensure_owner_admin_failed', ['company_id' => $companyId, 'code' => $e->errorCode, 'message' => $e->getMessage()]);
        }
    }

    /** provision 用的企业编码：前缀 + 机构编号（只留字母数字 - _），≤ 64 */
    public function companyCode(string $tenant): string
    {
        $core = preg_replace('/[^A-Za-z0-9_-]+/', '-', $tenant) ?? $tenant;
        $core = trim($core, '-');
        if ($core === '') {
            $core = substr(sha1($tenant), 0, 16);
        }

        return substr($this->provisionCodePrefix.$core, 0, 64);
    }
}
