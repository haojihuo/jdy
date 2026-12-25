<?php

namespace App\Domain\SystemApps;

use App\Domain\Menus\AdminPermService;
use App\Domain\Org\MembershipFreezeGuard;
use App\Domain\Org\UsersServiceClient;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgUserDept;
use App\Models\Tenant\SysAppAccessMember;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * 业务系统访问成员：系统管理页授权 + CUBE 可见系统列表。
 */
class SysAppAccessService
{
    public function __construct(
        private readonly TenantConnectionManager $tenantConnections,
        private readonly AdminPermService $adminPerm,
        private readonly SystemAppService $systemApps,
        private readonly UsersServiceClient $usersService,
        private readonly MembershipFreezeGuard $membershipFreeze
    ) {}

    /**
     * 是否可维护系统访问成员：超管，或具备 systemConfig edit 的管理员。
     */
    public function canManageAccess(int $companyId, int $platformUserId): bool
    {
        $level = $this->adminPerm->getPermissionLevel($companyId, $platformUserId);
        if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
            return true;
        }
        if ($level !== IamUser::PERMISSION_ADMIN) {
            return false;
        }

        $keys = $this->adminPerm->getEffectivePermKeys($companyId, $platformUserId);

        // 需在分组 items 中有 systemConfig 且非 none；getEffectivePermKeys 已排除 none
        // 进一步要求 edit：查库
        return $this->hasSystemConfigEdit($companyId, $platformUserId, $keys);
    }

    /**
     * @param  list<string>  $permKeys
     */
    private function hasSystemConfigEdit(int $companyId, int $platformUserId, array $permKeys): bool
    {
        if (! in_array('systemConfig', $permKeys, true)) {
            return false;
        }

        $this->tenantConnections->configureMysql($companyId);

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->first();
        if ($iam === null) {
            return false;
        }

        $groupIds = DB::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->table('admin_perm_group_member')
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->pluck('group_id')
            ->all();

        if ($groupIds === []) {
            return false;
        }

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->table('admin_perm_group_item as i')
            ->join('admin_perm_group as g', 'g.id', '=', 'i.group_id')
            ->where('i.company_id', $companyId)
            ->whereIn('i.group_id', $groupIds)
            ->where('g.status', 1)
            ->where('i.perm_key', 'systemConfig')
            ->where('i.access_level', 'edit')
            ->exists();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMembers(int $companyId, int $systemAppId): array
    {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertSystemAppExists($systemAppId);

        $rows = SysAppAccessMember::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('status', 1)
            ->orderBy('id')
            ->get();

        $iamIds = $rows->pluck('iam_user_id')->map(static fn ($id) => (int) $id)->all();
        $iamUsers = IamUser::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $iamIds)
            ->get()
            ->keyBy('id');

        $links = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->whereIn('iam_user_id', $iamIds)
            ->get()
            ->groupBy('iam_user_id');

        $deptIds = $links->flatten()->pluck('dept_id')->map(static fn ($id) => (int) $id)->all();
        foreach ($iamUsers as $iam) {
            if ($iam->primary_dept_id !== null) {
                $deptIds[] = (int) $iam->primary_dept_id;
            }
        }
        $deptIds = array_values(array_unique(array_filter($deptIds, static fn (int $id) => $id > 0)));

        $deptNames = $deptIds === []
            ? []
            : OrgDept::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $deptIds)
                ->pluck('name', 'id')
                ->all();

        $userIds = $iamUsers->pluck('user_id')->map(static fn ($id) => (int) $id)->all();
        $profiles = $this->usersService->batchProfiles($userIds, $companyId);

        $out = [];
        foreach ($rows as $row) {
            /** @var IamUser|null $iam */
            $iam = $iamUsers->get((int) $row->iam_user_id);
            $primaryName = '';
            $mobile = null;
            $memberStatus = null;
            if ($iam !== null) {
                if ($iam->primary_dept_id !== null) {
                    $primaryName = (string) ($deptNames[(int) $iam->primary_dept_id] ?? '');
                }
                if ($primaryName === '') {
                    $userLinks = $links->get($iam->id, collect());
                    $primaryLink = $userLinks->firstWhere('is_primary', true) ?? $userLinks->first();
                    if ($primaryLink !== null) {
                        $primaryName = (string) ($deptNames[(int) $primaryLink->dept_id] ?? '');
                    }
                }
                $profile = $profiles[(int) $iam->user_id] ?? null;
                $mobile = is_array($profile) ? ($profile['mobile'] ?? null) : null;
                $memberStatus = is_array($profile) ? ($profile['member_status'] ?? null) : null;
            }

            $out[] = [
                'iam_user_id' => (int) $row->iam_user_id,
                'user_id' => $iam ? (int) $iam->user_id : null,
                'display_name' => $iam ? (string) $iam->display_name : '',
                'employee_no' => $iam ? (string) ($iam->employee_no ?? '') : '',
                'permission_level' => $iam ? (string) $iam->permission_level : '',
                'email' => $iam ? $iam->email : null,
                'mobile' => $mobile,
                'member_status' => $memberStatus,
                'primary_department_name' => $primaryName,
            ];
        }

        return $out;
    }

    /**
     * @param  list<int>  $iamUserIds
     */
    public function replaceMembers(
        int $companyId,
        int $systemAppId,
        array $iamUserIds,
        ?int $grantedByPlatformUserId = null
    ): void {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertSystemAppExists($systemAppId);

        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $iamUserIds),
            static fn (int $id) => $id > 0
        )));

        if ($ids !== []) {
            $valid = IamUser::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $ids)
                ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();
            $validSet = array_fill_keys($valid, true);
            foreach ($ids as $id) {
                if (! isset($validSet[$id])) {
                    throw new InvalidArgumentException("iam_user_id {$id} is invalid or inactive");
                }
            }

            $this->membershipFreeze->assertNoneFrozen($companyId, $ids);
        }

        $grantedBy = null;
        if ($grantedByPlatformUserId !== null && $grantedByPlatformUserId > 0) {
            $operator = IamUser::query()
                ->where('company_id', $companyId)
                ->where('user_id', $grantedByPlatformUserId)
                ->first();
            $grantedBy = $operator ? (int) $operator->id : $grantedByPlatformUserId;
        }

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($companyId, $systemAppId, $ids, $grantedBy) {
            SysAppAccessMember::query()
                ->where('company_id', $companyId)
                ->where('system_app_id', $systemAppId)
                ->delete();

            foreach ($ids as $iamUserId) {
                SysAppAccessMember::query()->create([
                    'company_id' => $companyId,
                    'system_app_id' => $systemAppId,
                    'iam_user_id' => $iamUserId,
                    'status' => 1,
                    'granted_by' => $grantedBy,
                ]);
            }
        });
    }

    /**
     * 当前用户可在 CUBE 下看到的业务系统。
     * super_admin：全部；其余：sys_app_access_member 命中。
     *
     * @return list<array<string, mixed>>
     */
    public function listAccessibleSystemApps(int $companyId, int $platformUserId): array
    {
        $this->tenantConnections->configureMysql($companyId);

        $level = $this->adminPerm->getPermissionLevel($companyId, $platformUserId);
        if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
            return \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::pick($this->systemApps->list(null), \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::designableState()); // jdy2-close: hide closed
        }

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
            ->first();

        if ($iam === null) {
            return [];
        }

        $appIds = SysAppAccessMember::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->where('status', 1)
            ->pluck('system_app_id')
            ->map(static fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($appIds === []) {
            return [];
        }

        return SystemApp::query()
            ->whereIn('id', $appIds)
            ->orderBy('id')
            ->get()
            ->pipe(static fn ($apps) => \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::pick($apps, \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::designableState())); // jdy2-close: hide closed ids
    }

    /**
     * 当前用户「可搭建」的系统（表单设计器范围 build_scope）。
     * null=不限（全部）；[]=无分组/未配置，一个都不显示。
     *
     * @return list<array<string, mixed>>
     */
    public function listDesignableSystemApps(int $companyId, int $platformUserId): array
    {
        $this->tenantConnections->configureMysql($companyId);

        $ids = $this->adminPerm->effectiveBuildScopeSystemIds($companyId, $platformUserId);
        if ($ids === null) {
            return \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::pick($this->systemApps->list(null), \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::designableState()); // jdy2-close: hide closed
        }
        if ($ids === []) {
            return [];
        }

        return SystemApp::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->pipe(static fn ($apps) => \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::pick($apps, \App\Domain\SystemApps\Jdy2Close\SystemLifecycle::designableState())); // jdy2-close: hide closed ids
    }

    private function assertSystemAppExists(int $systemAppId): void
    {
        if ($this->systemApps->find($systemAppId) === null) {
            throw new RuntimeException('System app not found');
        }
    }
}
