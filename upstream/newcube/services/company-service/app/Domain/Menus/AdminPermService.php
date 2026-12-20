<?php

namespace App\Domain\Menus;

use App\Models\Tenant\AdminPermBuildScope;
use App\Models\Tenant\AdminPermGroup;
use App\Models\Tenant\AdminPermGroupItem;
use App\Models\Tenant\AdminPermGroupMember;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * 管理员权限分组：CRUD、成员/权限项/搭建范围、按用户汇总有效 perm_key。
 */
class AdminPermService
{
    public function __construct(
        private readonly TenantConnectionManager $tenantConnections
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listGroups(int $companyId, string $domain): array
    {
        $this->assertDomain($domain);
        $this->tenantConnections->configureMysql($companyId);

        $groups = AdminPermGroup::query()
            ->where('company_id', $companyId)
            ->where('domain', $domain)
            ->where('status', 1)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $out = [];
        foreach ($groups as $group) {
            $memberCount = AdminPermGroupMember::query()
                ->where('group_id', $group->id)
                ->count();
            $out[] = [
                'id' => (int) $group->id,
                'domain' => (string) $group->domain,
                'name' => (string) $group->name,
                'sort_order' => (int) $group->sort_order,
                'status' => (int) $group->status,
                'member_count' => $memberCount,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function createGroup(int $companyId, string $domain, string $name, ?int $createdBy = null): array
    {
        $this->assertDomain($domain);
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('group name is required');
        }

        $this->tenantConnections->configureMysql($companyId);

        $maxSort = (int) AdminPermGroup::query()
            ->where('company_id', $companyId)
            ->where('domain', $domain)
            ->max('sort_order');

        $group = AdminPermGroup::query()->create([
            'company_id' => $companyId,
            'domain' => $domain,
            'name' => $name,
            'sort_order' => $maxSort + 10,
            'status' => 1,
            'created_by' => $createdBy,
        ]);

        return [
            'id' => (int) $group->id,
            'domain' => (string) $group->domain,
            'name' => (string) $group->name,
            'sort_order' => (int) $group->sort_order,
            'status' => (int) $group->status,
            'member_count' => 0,
        ];
    }

    /**
     * @param  array{name?: string, sort_order?: int, status?: int}  $patch
     * @return array<string, mixed>
     */
    public function updateGroup(int $companyId, int $groupId, array $patch): array
    {
        $this->tenantConnections->configureMysql($companyId);
        $group = $this->findGroupOrFail($companyId, $groupId);

        if (array_key_exists('name', $patch)) {
            $name = trim((string) $patch['name']);
            if ($name === '') {
                throw new InvalidArgumentException('group name is required');
            }
            $group->name = $name;
        }
        if (array_key_exists('sort_order', $patch)) {
            $group->sort_order = (int) $patch['sort_order'];
        }
        if (array_key_exists('status', $patch)) {
            $group->status = (int) $patch['status'] === 0 ? 0 : 1;
        }
        $group->save();

        $memberCount = AdminPermGroupMember::query()->where('group_id', $group->id)->count();

        return [
            'id' => (int) $group->id,
            'domain' => (string) $group->domain,
            'name' => (string) $group->name,
            'sort_order' => (int) $group->sort_order,
            'status' => (int) $group->status,
            'member_count' => $memberCount,
        ];
    }

    public function deleteGroup(int $companyId, int $groupId): void
    {
        $this->tenantConnections->configureMysql($companyId);
        $group = $this->findGroupOrFail($companyId, $groupId);

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($group) {
            AdminPermGroupMember::query()->where('group_id', $group->id)->delete();
            AdminPermGroupItem::query()->where('group_id', $group->id)->delete();
            AdminPermBuildScope::query()->where('group_id', $group->id)->delete();
            $group->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getGroupDetail(int $companyId, int $groupId): array
    {
        $this->tenantConnections->configureMysql($companyId);
        $group = $this->findGroupOrFail($companyId, $groupId);

        $memberRows = AdminPermGroupMember::query()
            ->where('group_id', $group->id)
            ->orderBy('id')
            ->get();

        $iamIds = $memberRows->pluck('iam_user_id')->map(static fn ($id) => (int) $id)->all();
        $iamUsers = IamUser::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $iamIds)
            ->get()
            ->keyBy('id');

        $members = [];
        foreach ($memberRows as $row) {
            /** @var IamUser|null $iam */
            $iam = $iamUsers->get((int) $row->iam_user_id);
            $members[] = [
                'iam_user_id' => (int) $row->iam_user_id,
                'user_id' => $iam ? (int) $iam->user_id : null,
                'display_name' => $iam ? (string) $iam->display_name : '',
                'employee_no' => $iam ? (string) ($iam->employee_no ?? '') : '',
                'permission_level' => $iam ? (string) $iam->permission_level : '',
            ];
        }

        $items = AdminPermGroupItem::query()
            ->where('group_id', $group->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (AdminPermGroupItem $item) => [
                'perm_key' => (string) $item->perm_key,
                'access_level' => (string) $item->access_level,
            ])
            ->values()
            ->all();

        $scopeRows = AdminPermBuildScope::query()
            ->where('group_id', $group->id)
            ->orderBy('id')
            ->get();

        $scopeMode = 'all';
        $scopes = [];
        if ($scopeRows->isNotEmpty()) {
            $scopeMode = (string) ($scopeRows->first()->scope_mode ?? 'all');
            if ($scopeMode === 'custom') {
                foreach ($scopeRows as $scope) {
                    if ($scope->system_app_id === null) {
                        continue;
                    }
                    $scopes[] = [
                        'system_app_id' => (int) $scope->system_app_id,
                        'column_id' => $scope->column_id !== null ? (int) $scope->column_id : null,
                    ];
                }
            }
        }

        return [
            'id' => (int) $group->id,
            'domain' => (string) $group->domain,
            'name' => (string) $group->name,
            'sort_order' => (int) $group->sort_order,
            'status' => (int) $group->status,
            'members' => $members,
            'items' => $items,
            'build_scope' => [
                'scope_mode' => $scopeMode,
                'scopes' => $scopes,
            ],
        ];
    }

    /**
     * @param  list<int>  $iamUserIds
     */
    public function replaceMembers(int $companyId, int $groupId, array $iamUserIds): void
    {
        $this->tenantConnections->configureMysql($companyId);
        $group = $this->findGroupOrFail($companyId, $groupId);

        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $iamUserIds),
            static fn (int $id) => $id > 0
        )));

        if ($ids !== []) {
            $admins = IamUser::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $ids)
                ->where('permission_level', IamUser::PERMISSION_ADMIN)
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();
            $adminSet = array_fill_keys($admins, true);
            foreach ($ids as $id) {
                if (! isset($adminSet[$id])) {
                    throw new InvalidArgumentException("iam_user_id {$id} is not an admin member");
                }
            }
        }

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($companyId, $group, $ids) {
            AdminPermGroupMember::query()->where('group_id', $group->id)->delete();
            $now = now();
            foreach ($ids as $iamUserId) {
                AdminPermGroupMember::query()->create([
                    'company_id' => $companyId,
                    'group_id' => (int) $group->id,
                    'iam_user_id' => $iamUserId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    /**
     * @param  list<array{perm_key: string, access_level: string}>  $items
     */
    public function replaceItems(int $companyId, int $groupId, array $items): void
    {
        $this->tenantConnections->configureMysql($companyId);
        $group = $this->findGroupOrFail($companyId, $groupId);

        $normalized = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $permKey = trim((string) ($item['perm_key'] ?? ''));
            if ($permKey === '') {
                continue;
            }
            $level = strtolower(trim((string) ($item['access_level'] ?? 'none')));
            if (! in_array($level, ['none', 'view', 'edit'], true)) {
                throw new InvalidArgumentException("invalid access_level for {$permKey}");
            }
            $normalized[$permKey] = $level;
        }

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($companyId, $group, $normalized) {
            AdminPermGroupItem::query()->where('group_id', $group->id)->delete();
            $now = now();
            foreach ($normalized as $permKey => $level) {
                AdminPermGroupItem::query()->create([
                    'company_id' => $companyId,
                    'group_id' => (int) $group->id,
                    'perm_key' => $permKey,
                    'access_level' => $level,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    /**
     * @param  list<array{system_app_id: int, column_id?: int|null}>  $scopes
     */
    public function replaceBuildScopes(int $companyId, int $groupId, string $scopeMode, array $scopes = []): void
    {
        $scopeMode = strtolower(trim($scopeMode));
        if (! in_array($scopeMode, ['all', 'custom'], true)) {
            throw new InvalidArgumentException('invalid scope_mode');
        }

        $this->tenantConnections->configureMysql($companyId);
        $group = $this->findGroupOrFail($companyId, $groupId);

        if ($scopeMode === 'custom' && $scopes === []) {
            throw new InvalidArgumentException('custom scope requires scopes');
        }

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($companyId, $group, $scopeMode, $scopes) {
            AdminPermBuildScope::query()->where('group_id', $group->id)->delete();
            $now = now();

            if ($scopeMode === 'all') {
                AdminPermBuildScope::query()->create([
                    'company_id' => $companyId,
                    'group_id' => (int) $group->id,
                    'scope_mode' => 'all',
                    'system_app_id' => null,
                    'column_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return;
            }

            foreach ($scopes as $scope) {
                if (! is_array($scope)) {
                    continue;
                }
                $systemAppId = (int) ($scope['system_app_id'] ?? 0);
                if ($systemAppId <= 0) {
                    continue;
                }
                $columnId = isset($scope['column_id']) ? (int) $scope['column_id'] : null;
                AdminPermBuildScope::query()->create([
                    'company_id' => $companyId,
                    'group_id' => (int) $group->id,
                    'scope_mode' => 'custom',
                    'system_app_id' => $systemAppId,
                    'column_id' => $columnId > 0 ? $columnId : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function getPermissionLevel(int $companyId, int $platformUserId): ?string
    {
        if ($companyId <= 0 || $platformUserId <= 0) {
            return null;
        }

        $this->tenantConnections->configureMysql($companyId);

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
            ->first();

        return $iam ? (string) $iam->permission_level : null;
    }

    /**
     * @return list<string>
     */
    public function getEffectivePermKeys(int $companyId, int $platformUserId): array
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

        if ($iam === null || $iam->permission_level !== IamUser::PERMISSION_ADMIN) {
            return [];
        }

        $groupIds = AdminPermGroupMember::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->pluck('group_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if ($groupIds === []) {
            return [];
        }

        $activeGroupIds = AdminPermGroup::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $groupIds)
            ->where('status', 1)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if ($activeGroupIds === []) {
            return [];
        }

        return AdminPermGroupItem::query()
            ->where('company_id', $companyId)
            ->whereIn('group_id', $activeGroupIds)
            ->where('access_level', '!=', 'none')
            ->pluck('perm_key')
            ->map(static fn ($key) => (string) $key)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 管理员对指定 perm_key 的有效级别（跨其所有启用分组取最高：edit > view > none）。
     *
     * 非 admin / 无分组 / 未配置该项时返回 none。
     *
     * @return 'none'|'view'|'edit'
     */
    public function getEffectiveAccessLevel(int $companyId, int $platformUserId, string $permKey): string
    {
        $permKey = trim($permKey);
        if ($companyId <= 0 || $platformUserId <= 0 || $permKey === '') {
            return 'none';
        }

        $this->tenantConnections->configureMysql($companyId);

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
            ->first();

        if ($iam === null || $iam->permission_level !== IamUser::PERMISSION_ADMIN) {
            return 'none';
        }

        $groupIds = AdminPermGroupMember::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->pluck('group_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if ($groupIds === []) {
            return 'none';
        }

        $activeGroupIds = AdminPermGroup::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $groupIds)
            ->where('status', 1)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if ($activeGroupIds === []) {
            return 'none';
        }

        $levels = AdminPermGroupItem::query()
            ->where('company_id', $companyId)
            ->whereIn('group_id', $activeGroupIds)
            ->where('perm_key', $permKey)
            ->pluck('access_level')
            ->map(static fn ($level) => strtolower(trim((string) $level)))
            ->all();

        $rank = ['none' => 0, 'view' => 1, 'edit' => 2];
        $best = 'none';
        foreach ($levels as $level) {
            if (! isset($rank[$level])) {
                continue;
            }
            if ($rank[$level] > $rank[$best]) {
                $best = $level;
            }
        }

        return $best;
    }

    /**
     * @return array{permission_level: string|null, perm_keys: list<string>}
     */
    public function effectiveForPlatformUser(int $companyId, int $platformUserId): array
    {
        $level = $this->getPermissionLevel($companyId, $platformUserId);

        return [
            'permission_level' => $level,
            'perm_keys' => $level === IamUser::PERMISSION_ADMIN
                ? $this->getEffectivePermKeys($companyId, $platformUserId)
                : [],
        ];
    }

    /**
     * 当前平台用户「可搭建」系统范围（表单设计器 build_scope）。
     *
     * 返回值语义：
     *   null      => 不限（全部系统）：超管，或任一启用分组显式选择「全部系统」
     *   list<int> => 仅这些 system_app_id；空数组表示无分组/未配置，一个都不显示
     *
     * @return list<int>|null
     */
    public function effectiveBuildScopeSystemIds(int $companyId, int $platformUserId): ?array
    {
        $level = $this->getPermissionLevel($companyId, $platformUserId);
        if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
            return null;
        }
        if ($level !== IamUser::PERMISSION_ADMIN) {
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

        $groupIds = AdminPermGroupMember::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->pluck('group_id')
            ->map(static fn ($id) => (int) $id)
            ->all();
        if ($groupIds === []) {
            return [];
        }

        $activeGroupIds = AdminPermGroup::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $groupIds)
            ->where('status', 1)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();
        if ($activeGroupIds === []) {
            return [];
        }

        $ids = [];
        $anyAll = false;
        foreach ($activeGroupIds as $gid) {
            $rows = AdminPermBuildScope::query()->where('group_id', $gid)->get();
            if ($rows->isEmpty()) {
                // 未配置 build_scope：不贡献任何系统
                continue;
            }
            if ((string) ($rows->first()->scope_mode ?? 'all') !== 'custom') {
                // 显式「全部系统」
                $anyAll = true;
                continue;
            }
            foreach ($rows as $row) {
                if ($row->system_app_id !== null) {
                    $ids[(int) $row->system_app_id] = true;
                }
            }
        }

        if ($anyAll) {
            return null;
        }

        return array_values(array_map('intval', array_keys($ids)));
    }

    private function findGroupOrFail(int $companyId, int $groupId): AdminPermGroup
    {
        /** @var AdminPermGroup|null $group */
        $group = AdminPermGroup::query()
            ->where('company_id', $companyId)
            ->where('id', $groupId)
            ->first();

        if ($group === null) {
            throw new RuntimeException('admin perm group not found');
        }

        return $group;
    }

    private function assertDomain(string $domain): void
    {
        if (! in_array($domain, ['cloud', 'basic'], true)) {
            throw new InvalidArgumentException('invalid domain');
        }
    }
}
