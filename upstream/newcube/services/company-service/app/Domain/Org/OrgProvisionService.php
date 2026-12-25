<?php

namespace App\Domain\Org;

use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgUserDept;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 建企后租户库组织种子：根部门 + 创建人 iam_user + org_user_dept。
 *
 * 幂等：根部门与创建人成员关系分步补齐，避免「已有 org_dept 则整段跳过」导致 iam_user 缺失。
 */
class OrgProvisionService
{
    public function __construct(
        private readonly TenantConnectionManager $tenantConnectionManager,
        private readonly UsersServiceClient $usersService
    ) {}

    public function seedIfNeeded(Company $company): void
    {
        $companyId = (int) $company->id;
        if ($companyId <= 0) {
            return;
        }

        $this->tenantConnectionManager->configureMysql($companyId);

        $rootDept = $this->ensureRootDepartment($company);
        $this->ensureCreatorIamUser($company, $rootDept);
    }

    /**
     * 已开通企业的轻量检查：根部门与创建人成员都在时不进入种子事务。
     */
    public function seedIfMissing(Company $company): void
    {
        $companyId = (int) $company->id;
        if ($companyId <= 0) {
            return;
        }

        $this->tenantConnectionManager->configureMysql($companyId);

        $hasRoot = OrgDept::query()
            ->where('company_id', $companyId)
            ->whereNull('parent_id')
            ->exists();
        $creatorUserId = (int) ($company->creator_user_id ?? 0);
        $hasCreator = $creatorUserId <= 0 || IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $creatorUserId)
            ->exists();

        if ($hasRoot && $hasCreator) {
            return;
        }

        $this->seedIfNeeded($company);
    }

    /**
     * 确保企业根部门存在（parent_id = null）。
     */
    public function ensureRootDepartment(Company $company): ?OrgDept
    {
        $companyId = (int) $company->id;
        if ($companyId <= 0) {
            return null;
        }

        /** @var OrgDept|null $existing */
        $existing = OrgDept::query()
            ->where('company_id', $companyId)
            ->whereNull('parent_id')
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $companyName = \App\Support\Jdy2\TextClip::to((string) $company->name, 128); // jdy2: org_dept.name 最长 128
        if ($companyName === '') {
            $companyName = '企业根部门';
        }

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use (
            $companyId,
            $companyName
        ): OrgDept {
            /** @var OrgDept|null $lockedExisting */
            $lockedExisting = OrgDept::query()
                ->where('company_id', $companyId)
                ->whereNull('parent_id')
                ->lockForUpdate()
                ->orderBy('id')
                ->first();

            if ($lockedExisting !== null) {
                return $lockedExisting;
            }

            /** @var OrgDept $rootDept */
            $rootDept = OrgDept::query()->create([
                'company_id' => $companyId,
                'parent_id' => null,
                'name' => $companyName,
                'sort_order' => 0,
                'status' => 1,
                'path' => '/',
                'depth' => 0,
            ]);

            $rootDept->forceFill([
                'path' => '/'.$rootDept->id.'/',
            ])->save();

            return $rootDept;
        });
    }

    /**
     * 公司主数据改名后：仅当根部门名称仍等于旧公司名时，同步为新公司名。
     * 若根部门曾被手动改名，则不覆盖。
     */
    public function renameRootIfMatchesOldCompanyName(Company $company, string $oldName, string $newName): bool
    {
        $companyId = (int) $company->id;
        $oldName = \App\Support\Jdy2\TextClip::to($oldName, 128); // jdy2: 根部门名就是截过的，比对和改名都用截过的
        $newName = \App\Support\Jdy2\TextClip::to($newName, 128);
        if ($companyId <= 0 || $oldName === '' || $newName === '' || $oldName === $newName) {
            return false;
        }

        $this->tenantConnectionManager->configureMysql($companyId);

        /** @var OrgDept|null $root */
        $root = OrgDept::query()
            ->where('company_id', $companyId)
            ->whereNull('parent_id')
            ->orderBy('id')
            ->first();

        if ($root === null) {
            return false;
        }

        if (trim((string) $root->name) !== $oldName) {
            return false;
        }

        $root->name = $newName;
        $root->save();

        return true;
    }

    /**
     * 确保创建人写入 iam_user 并关联根部门。
     */
    public function ensureCreatorIamUser(Company $company, ?OrgDept $rootDept = null): void
    {
        $companyId = (int) $company->id;
        $creatorUserId = (int) ($company->creator_user_id ?? 0);

        if ($companyId <= 0) {
            return;
        }

        if ($creatorUserId <= 0) {
            Log::warning('org.provision.skip_creator_membership', [
                'company_id' => $companyId,
                'reason' => 'missing creator_user_id on company record',
            ]);

            return;
        }

        if ($rootDept === null) {
            $rootDept = $this->ensureRootDepartment($company);
        }

        if ($rootDept === null) {
            Log::warning('org.provision.skip_creator_membership', [
                'company_id' => $companyId,
                'reason' => 'root department is missing',
            ]);

            return;
        }

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use (
            $company,
            $companyId,
            $creatorUserId,
            $rootDept
        ): void {
            /** @var IamUser|null $iamUser */
            $iamUser = IamUser::withTrashed()
                ->where('company_id', $companyId)
                ->where('user_id', $creatorUserId)
                ->lockForUpdate()
                ->first();

            if ($iamUser !== null && $iamUser->trashed()) {
                $iamUser->restore();
            }

            if ($iamUser === null) {
                $displayName = $this->resolveCreatorDisplayName($company);

                /** @var IamUser $iamUser */
                $iamUser = IamUser::query()->create([
                    'company_id' => $companyId,
                    'user_id' => $creatorUserId,
                    'display_name' => $displayName,
                    'permission_level' => IamUser::PERMISSION_SUPER_ADMIN,
                    'primary_dept_id' => $rootDept->id,
                    'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
                    'created_by' => $creatorUserId,
                ]);
            }

            $this->ensureCreatorDepartment($companyId, $iamUser, $rootDept);
        });

        $this->syncCreatorPermissionLevel($companyId, $creatorUserId);
    }

    /**
     * 创建人没有任何部门时挂到根部门；已有部门时只修复失效的主部门，不覆盖通讯录中的调整。
     */
    private function ensureCreatorDepartment(int $companyId, IamUser $iamUser, OrgDept $rootDept): void
    {
        $links = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUser->id)
            ->orderBy('id')
            ->get();

        if ($links->isEmpty()) {
            OrgUserDept::query()->create([
                'company_id' => $companyId,
                'iam_user_id' => $iamUser->id,
                'dept_id' => $rootDept->id,
                'is_primary' => true,
                'is_dept_head' => true,
                'joined_at' => now(),
            ]);

            if ((int) $iamUser->primary_dept_id !== (int) $rootDept->id) {
                $iamUser->forceFill(['primary_dept_id' => $rootDept->id])->save();
            }

            return;
        }

        $primaryDeptId = (int) ($iamUser->primary_dept_id ?? 0);
        if ($links->contains(static fn (OrgUserDept $link) => (int) $link->dept_id === $primaryDeptId)) {
            return;
        }

        $primaryLink = $links->first(static fn (OrgUserDept $link) => (bool) $link->is_primary) ?? $links->first();
        $primaryDeptId = (int) $primaryLink->dept_id;

        $iamUser->forceFill(['primary_dept_id' => $primaryDeptId])->save();

        OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUser->id)
            ->update(['is_primary' => false]);

        OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUser->id)
            ->where('dept_id', $primaryDeptId)
            ->update(['is_primary' => true]);
    }

    /**
     * 修复历史种子把创建人主部门改回根部门留下的数据。
     *
     * 仅处理主部门为根部门、且另有唯一一个非根部门标记为主部门的创建人：
     * - 根部门关联也标记为主部门：该关联是种子补建的，删除并以另一部门为主部门；
     * - 根部门关联未标记主部门：仅把主部门改回被标记的部门。
     *
     * @return string|null 需要修复时返回说明，无需修复返回 null
     */
    public function repairCreatorPrimaryDepartment(Company $company, bool $apply): ?string
    {
        $companyId = (int) $company->id;
        $creatorUserId = (int) ($company->creator_user_id ?? 0);
        if ($companyId <= 0 || $creatorUserId <= 0) {
            return null;
        }

        $this->tenantConnectionManager->configureMysql($companyId);

        /** @var OrgDept|null $rootDept */
        $rootDept = OrgDept::query()
            ->where('company_id', $companyId)
            ->whereNull('parent_id')
            ->orderBy('id')
            ->first();
        /** @var IamUser|null $iamUser */
        $iamUser = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $creatorUserId)
            ->first();
        if ($rootDept === null || $iamUser === null || (int) $iamUser->primary_dept_id !== (int) $rootDept->id) {
            return null;
        }

        $links = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUser->id)
            ->get();
        $rootLink = $links->first(static fn (OrgUserDept $link) => (int) $link->dept_id === (int) $rootDept->id);
        $markedOthers = $links->filter(
            static fn (OrgUserDept $link) => (bool) $link->is_primary && (int) $link->dept_id !== (int) $rootDept->id
        );
        if ($markedOthers->count() !== 1) {
            return null;
        }

        $targetDeptId = (int) $markedOthers->first()->dept_id;
        $dropRootLink = $rootLink !== null && (bool) $rootLink->is_primary;
        $summary = "iam_user_id={$iamUser->id} primary_dept_id {$rootDept->id} -> {$targetDeptId}"
            .($dropRootLink ? " (remove auto-linked root dept {$rootDept->id})" : '');

        if (! $apply) {
            return $summary;
        }

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use (
            $iamUser,
            $rootLink,
            $dropRootLink,
            $targetDeptId
        ): void {
            if ($dropRootLink) {
                $rootLink->delete();
            }
            $iamUser->forceFill(['primary_dept_id' => $targetDeptId])->save();
        });

        return $summary;
    }

    /**
     * 将创建人角色快照同步到用户主库（失败仅记日志，不阻断建企种子）。
     */
    private function syncCreatorPermissionLevel(int $companyId, int $creatorUserId): void
    {
        try {
            /** @var IamUser|null $iam */
            $iam = IamUser::query()
                ->where('company_id', $companyId)
                ->where('user_id', $creatorUserId)
                ->first();

            if ($iam === null) {
                return;
            }

            $level = (string) $iam->permission_level;
            if ($level === '') {
                $level = IamUser::PERMISSION_SUPER_ADMIN;
            }

            $this->usersService->ensureCompanyMembership($creatorUserId, $companyId, $level);
        } catch (\Throwable $e) {
            Log::warning('org.provision.sync_creator_permission_failed', [
                'company_id' => $companyId,
                'creator_user_id' => $creatorUserId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function resolveCreatorDisplayName(Company $company): string
    {
        $contact = \App\Support\Jdy2\TextClip::to((string) ($company->contact ?? ''), 64); // jdy2: iam_user.display_name 最长 64
        if ($contact !== '') {
            return $contact;
        }

        return '企业管理员';
    }
}
