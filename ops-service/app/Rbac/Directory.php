<?php

namespace App\Rbac;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 员工、角色、权限点的读取与汇总（网关 resolve、/me、内部 check、各控制器共用）。
 * 规则：员工多角色取并集；持有 super_admin 角色 = 全部权限点（含以后新增的）；停用 / 离职 / 过期 = 不是在职员工。
 */
final class Directory
{
    public static function isPlatformCompany(int $companyId): bool
    {
        return $companyId > 0 && in_array($companyId, (array) config('ops.platform_company_ids', [1]), true);
    }

    public static function staffByUser(int $userId): ?object
    {
        return $userId > 0 ? DB::table('ops_staff')->where('linked_user_id', $userId)->first() : null;
    }

    public static function staff(int $id): ?object
    {
        return $id > 0 ? DB::table('ops_staff')->where('id', $id)->first() : null;
    }

    /** null = 在职；否则 disabled / left / expired */
    public static function inactiveReason(object $staff): ?string
    {
        if ($staff->status !== 'active') {
            return $staff->status === 'left' ? 'left' : 'disabled';
        }
        if ($staff->expires_at !== null && CarbonImmutable::parse((string) $staff->expires_at)->isPast()) {
            return 'expired';
        }

        return null;
    }

    public static function superRoleId(): int
    {
        return (int) DB::table('ops_roles')->where('code', BuiltinRoles::SUPER)->value('id');
    }

    /** 是否持有超级管理员角色（不看在职状态） */
    public static function holdsSuper(int $staffId): bool
    {
        $super = self::superRoleId();

        return $super > 0 && DB::table('ops_staff_roles')->where('staff_id', $staffId)->where('role_id', $super)->exists();
    }

    /** @return list<int> */
    public static function roleIdsOf(int $staffId): array
    {
        return DB::table('ops_staff_roles')->where('staff_id', $staffId)->orderBy('role_id')->pluck('role_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * 一组角色的权限点并集（含 super_admin 时 = 全部）。
     *
     * @param  list<int>  $roleIds
     * @return array{perms: list<string>, is_super: bool}
     */
    public static function permsOfRoles(array $roleIds): array
    {
        if ($roleIds === []) {
            return ['perms' => [], 'is_super' => false];
        }
        $super = self::superRoleId();
        if ($super > 0 && in_array($super, $roleIds, true)) {
            return ['perms' => Catalog::keys(), 'is_super' => true];
        }
        $valid = array_flip(Catalog::keys());
        $perms = DB::table('ops_role_permissions')->whereIn('role_id', $roleIds)->distinct()->pluck('perm_key')
            ->filter(fn ($k) => isset($valid[$k]))->values()->all();
        sort($perms);

        return ['perms' => array_values($perms), 'is_super' => false];
    }

    /** @return list<string> */
    public static function rolePerms(object $role): array
    {
        if ($role->code === BuiltinRoles::SUPER) {
            return Catalog::keys();
        }
        $perms = DB::table('ops_role_permissions')->where('role_id', $role->id)->orderBy('perm_key')->pluck('perm_key')->all();

        return array_values($perms);
    }

    /**
     * 员工的完整画像（不含 TOTP 密钥）。
     *
     * @return array<string, mixed>
     */
    public static function profile(object $staff): array
    {
        $reason = self::inactiveReason($staff);
        $roleIds = self::roleIdsOf((int) $staff->id);
        $roles = $roleIds === [] ? [] : DB::table('ops_roles')->whereIn('id', $roleIds)->orderBy('id')->get(['id', 'code', 'name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name])->all();
        $agg = $reason === null ? self::permsOfRoles($roleIds) : ['perms' => [], 'is_super' => false];

        return [
            'is_staff' => true,
            'staff_id' => (int) $staff->id,
            'user_id' => (int) $staff->linked_user_id,
            'name' => (string) $staff->name,
            'status' => (string) $staff->status,
            'active' => $reason === null,
            'inactive_reason' => $reason,
            'expires_at' => self::iso($staff->expires_at),
            'is_super' => $agg['is_super'],
            'roles' => $roles,
            'perms' => $agg['perms'],
            'scopes' => self::scopes((int) $staff->id),
            'totp_enabled' => $staff->totp_enabled_at !== null && $staff->totp_secret !== null,
        ];
    }

    /**
     * 数据范围（本波只存储与下发）：module => {type, ids, expires_at}；没登记的模块 = all。过期的条目视为 all。
     *
     * @return array<string, array{type: string, ids: list<int>, expires_at: ?string}>
     */
    public static function scopes(int $staffId): array
    {
        $out = [];
        foreach (DB::table('ops_data_scopes')->where('staff_id', $staffId)->orderBy('module')->get() as $s) {
            if ($s->expires_at !== null && CarbonImmutable::parse((string) $s->expires_at)->isPast()) {
                continue;
            }
            $ids = array_values(array_filter(array_map('intval', (array) json_decode((string) $s->ids, true)), fn ($i) => $i > 0));
            $out[(string) $s->module] = ['type' => (string) $s->scope_type, 'ids' => $ids, 'expires_at' => self::iso($s->expires_at)];
        }

        return $out;
    }

    /**
     * 菜单（F5）：持有的点对应的菜单 routeKey。
     *
     * @param  list<string>  $perms
     * @return list<string>
     */
    public static function menuKeys(array $perms): array
    {
        $by = Catalog::byKey();
        $keys = [];
        foreach ($perms as $p) {
            $m = $by[$p]['menu'] ?? null;
            if (is_string($m)) {
                $keys[$m] = true;
            }
        }
        $out = array_keys($keys);
        sort($out);

        return $out;
    }

    /** 字典登记过的全部菜单 routeKey（网关只过滤这些；字典外的菜单不受 F5 影响） @return list<string> */
    public static function governedMenus(): array
    {
        $out = array_values(array_unique(array_filter(array_column(Catalog::all(), 'menu'), 'is_string')));
        sort($out);

        return $out;
    }

    public static function activeSuperCount(?int $excludeStaffId = null): int
    {
        $super = self::superRoleId();
        if ($super <= 0) {
            return 0;
        }
        $q = DB::table('ops_staff_roles')->join('ops_staff', 'ops_staff.id', '=', 'ops_staff_roles.staff_id')
            ->where('ops_staff_roles.role_id', $super)->where('ops_staff.status', 'active')
            ->where(fn ($w) => $w->whereNull('ops_staff.expires_at')->orWhere('ops_staff.expires_at', '>', now()));
        if ($excludeStaffId !== null) {
            $q->where('ops_staff.id', '<>', $excludeStaffId);
        }

        return (int) $q->count();
    }

    /**
     * F3 种子兜底：平台企业超管来访时自动成为员工并授 super_admin（只在没有员工行时；停用 / 离职的不动）。
     * R18 / S13-2：缺省关（ops.auto_enroll_super）。关着时只在全平台没有一位在职超管时登记，保证新装或误停用后不锁死。
     * 自动登记的人没有证件，参加不了两人审核，要另一位超管核对证件后登记。
     */
    public static function enrollIfSuper(int $userId, int $companyId, string $companyRole, string $name): ?object
    {
        if ($companyRole !== 'super_admin' || ! self::isPlatformCompany($companyId) || $userId <= 0) {
            return null;
        }
        if (! (bool) config('ops.auto_enroll_super', false) && self::activeSuperCount() > 0) {
            return null;
        }
        $super = self::superRoleId();
        if ($super <= 0) {
            return null; // 字典还没同步（ops:sync-permissions 没跑）
        }
        try {
            DB::transaction(function () use ($userId, $name, $super): void {
                if (DB::table('ops_staff')->where('linked_user_id', $userId)->exists()) {
                    return;
                }
                $id = (int) DB::table('ops_staff')->insertGetId([
                    'linked_user_id' => $userId, 'name' => self::cleanName($name, $userId), 'status' => 'active', 'enrolled_via' => 'auto',
                    'roles_version' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('ops_staff_roles')->insert(['staff_id' => $id, 'role_id' => $super, 'granted_by' => null, 'created_at' => now()]);
            });
        } catch (\Throwable) {
            // 并发两次首访：唯一键冲突，读回来即可
        }
        $staff = self::staffByUser($userId);
        if ($staff !== null) {
            StaffMap::write();
        }

        return $staff;
    }

    public static function cleanName(string $name, int $userId): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));

        return mb_substr($name !== '' ? $name : '用户 '.$userId, 0, 64);
    }

    public static function iso(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : CarbonImmutable::parse((string) $v)->setTimezone(config('app.timezone'))->toIso8601String();
    }
}
