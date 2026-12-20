<?php

namespace App\Domain\Menus;

use App\Models\Tenant\IamUser;
use App\Models\Tenant\MemberMenuGrant;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * 员工侧栏菜单授权：配置 + 运行时有效 route_key。
 */
class MemberMenuGrantService
{
    public function __construct(
        private readonly TenantConnectionManager $tenantConnections,
        private readonly AdminPermService $adminPerm,
        private readonly PlatformMenuTemplateClient $platformMenus
    ) {}

    /**
     * 是否可维护员工菜单授权：超管，或具备 internalOrg edit 的管理员。
     */
    public function canManageGrants(int $companyId, int $platformUserId): bool
    {
        $level = $this->adminPerm->getPermissionLevel($companyId, $platformUserId);
        if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
            return true;
        }
        if ($level !== IamUser::PERMISSION_ADMIN) {
            return false;
        }

        return $this->hasInternalOrgEdit($companyId, $platformUserId);
    }

    private function hasInternalOrgEdit(int $companyId, int $platformUserId): bool
    {
        $keys = $this->adminPerm->getEffectivePermKeys($companyId, $platformUserId);
        if (! in_array('internalOrg', $keys, true)) {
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
            ->where('i.perm_key', 'internalOrg')
            ->where('i.access_level', 'edit')
            ->exists();
    }

    /**
     * 可授给员工的菜单（平台模板 assignable_to_employee=1）。
     *
     * @return list<array{route_key: string, title: string, perm_key: string|null, domain: string|null}>
     */
    public function listAssignableCatalog(): array
    {
        $items = $this->platformMenus->listAssignableToEmployee();
        $out = [];
        foreach ($items as $item) {
            $routeKey = (string) ($item['route_key'] ?? '');
            if ($routeKey === '') {
                continue;
            }
            $out[] = [
                'route_key' => $routeKey,
                'title' => (string) ($item['title'] ?? $routeKey),
                'perm_key' => isset($item['perm_key']) && $item['perm_key'] !== ''
                    ? (string) $item['perm_key']
                    : null,
                'domain' => isset($item['domain']) && $item['domain'] !== ''
                    ? (string) $item['domain']
                    : null,
            ];
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public function listGrantedRouteKeys(int $companyId, int $iamUserId): array
    {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertEmployeeIamUser($companyId, $iamUserId);

        return MemberMenuGrant::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUserId)
            ->where('status', 1)
            ->orderBy('id')
            ->pluck('route_key')
            ->map(static fn ($key) => (string) $key)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $routeKeys
     * @return list<string>
     */
    public function replaceGrants(
        int $companyId,
        int $iamUserId,
        array $routeKeys,
        ?int $grantedByPlatformUserId = null
    ): array {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertEmployeeIamUser($companyId, $iamUserId);

        $allowed = [];
        foreach ($this->listAssignableCatalog() as $item) {
            $allowed[$item['route_key']] = true;
        }

        $keys = [];
        foreach ($routeKeys as $raw) {
            $key = is_string($raw) ? trim($raw) : '';
            if ($key === '') {
                continue;
            }
            if (! isset($allowed[$key])) {
                throw new InvalidArgumentException("route_key {$key} is not assignable to employee");
            }
            $keys[$key] = true;
        }
        $keys = array_keys($keys);

        $grantedBy = null;
        if ($grantedByPlatformUserId !== null && $grantedByPlatformUserId > 0) {
            $operator = IamUser::query()
                ->where('company_id', $companyId)
                ->where('user_id', $grantedByPlatformUserId)
                ->first();
            $grantedBy = $operator ? (int) $operator->id : $grantedByPlatformUserId;
        }

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($companyId, $iamUserId, $keys, $grantedBy) {
            MemberMenuGrant::query()
                ->where('company_id', $companyId)
                ->where('iam_user_id', $iamUserId)
                ->delete();

            foreach ($keys as $routeKey) {
                MemberMenuGrant::query()->create([
                    'company_id' => $companyId,
                    'iam_user_id' => $iamUserId,
                    'route_key' => $routeKey,
                    'status' => 1,
                    'granted_by' => $grantedBy,
                ]);
            }
        });

        return $this->listGrantedRouteKeys($companyId, $iamUserId);
    }

    /**
     * 平台用户有效的员工菜单 route_key（供菜单组装）。
     *
     * @return list<string>
     */
    public function effectiveRouteKeysForPlatformUser(int $companyId, int $platformUserId): array
    {
        if ($companyId <= 0 || $platformUserId <= 0) {
            return [];
        }

        $this->tenantConnections->configureMysql($companyId);

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
            ->first();

        if ($iam === null) {
            return [];
        }

        // 仅员工身份走 member_menu_grant；超管/管理员不依赖本表
        if ((string) $iam->permission_level !== IamUser::PERMISSION_EMPLOYEE) {
            return [];
        }

        return MemberMenuGrant::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->where('status', 1)
            ->pluck('route_key')
            ->map(static fn ($key) => (string) $key)
            ->unique()
            ->values()
            ->all();
    }

    private function assertEmployeeIamUser(int $companyId, int $iamUserId): void
    {
        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('id', $iamUserId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
            ->first();

        if ($iam === null) {
            throw new RuntimeException('iam user not found or inactive');
        }

        if ((string) $iam->permission_level !== IamUser::PERMISSION_EMPLOYEE) {
            throw new InvalidArgumentException('only employee can receive member menu grants');
        }
    }
}
