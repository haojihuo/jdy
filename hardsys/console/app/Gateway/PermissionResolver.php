<?php

namespace App\Gateway;

use App\Models\HsRoleMapping;
use App\Models\HsSystem;

/**
 * 系统权限点 ↔ 平台身份的映射（方案 §5.2）：
 * 给定成员（等级 / 部门 / user_id），算出他在这套系统里有哪些权限点、每个点的数据范围（self / dept / all）。
 * 多条映射命中同一权限点时取最宽范围；企业超管天然全权限 + all。
 */
final class PermissionResolver
{
    /**
     * @param  list<int>  $deptIds
     * @return array<string, string> permission => data_scope
     */
    public function resolve(HsSystem $system, int $userId, string $level, array $deptIds): array
    {
        $declared = $this->declaredPermissions($system);

        if ($level === 'super_admin') {
            return array_fill_keys($declared, 'all');
        }

        $out = [];
        /** @var HsRoleMapping $m */
        foreach ($system->roleMappings()->get() as $m) {
            if (! $m->matches($userId, $level, $deptIds)) {
                continue;
            }
            $cur = $out[$m->permission] ?? null;
            if ($cur === null || HsRoleMapping::SCOPE_RANK[$m->data_scope] > HsRoleMapping::SCOPE_RANK[$cur]) {
                $out[$m->permission] = $m->data_scope;
            }
        }
        ksort($out);

        return $out;
    }

    /** 系统声明的权限点（manifest.permissions[].key） @return list<string> */
    public function declaredPermissions(HsSystem $system): array
    {
        $keys = [];
        foreach ((array) ($system->manifest['permissions'] ?? []) as $p) {
            if (is_array($p) && isset($p['key'])) {
                $keys[] = (string) $p['key'];
            } elseif (is_string($p)) {
                $keys[] = $p;
            }
        }
        // 已配置映射里出现、但 manifest 没声明的点也算（手工配置优先于声明）
        foreach ($system->roleMappings()->pluck('permission') as $p) {
            $keys[] = (string) $p;
        }

        return array_values(array_unique($keys));
    }

    /**
     * 按 manifest 的默认映射初始化 hs_role_mappings（只在该系统还没有任何映射时做）。
     * manifest.permissions[]: {key, label, default:{levels:[...], data_scope:{employee:'dept', admin:'all'}}}
     */
    public function seedDefaults(HsSystem $system): int
    {
        if ($system->roleMappings()->exists()) {
            return 0;
        }
        $n = 0;
        foreach ((array) ($system->manifest['permissions'] ?? []) as $p) {
            if (! is_array($p) || empty($p['key'])) {
                continue;
            }
            $default = (array) ($p['default'] ?? []);
            $levels = (array) ($default['levels'] ?? ['super_admin', 'admin', 'employee']);
            $scopes = (array) ($default['data_scope'] ?? []);
            foreach ($levels as $lv) {
                $lv = (string) $lv;
                if (! in_array($lv, HsSystem::LEVELS, true)) {
                    continue;
                }
                $scope = (string) ($scopes[$lv] ?? ($lv === 'employee' ? 'self' : 'all'));
                if (! in_array($scope, HsRoleMapping::DATA_SCOPES, true)) {
                    $scope = 'self';
                }
                HsRoleMapping::query()->create([
                    'system_id' => $system->id,
                    'permission' => (string) $p['key'],
                    'subject_type' => 'level',
                    'subject_id' => $lv,
                    'data_scope' => $scope,
                ]);
                $n++;
            }
        }

        return $n;
    }
}
