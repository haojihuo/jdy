<?php

namespace App\Rbac;

use Illuminate\Support\Facades\DB;

/**
 * 字典与种子入库（幂等；部署脚本每次跑 ops:sync-permissions）：
 *   1. Catalog → ops_permissions：新增的插入、改名 / 改级别的更新、字典里没有了的标 deprecated_at（不删：可能还有角色在用）；
 *   2. 内置角色：没有才建，并按 BuiltinRoles 规则展开权限点（之后的修改一律走角色变更双审，这里不覆盖）；
 *      super_admin 的权限点是动态「全部」，不写 ops_role_permissions；
 *   3. SoD 规则：没有才建（Y1-权限点.md §3 的两条）。
 */
final class PermissionSync
{
    /** @return array{added: int, updated: int, deprecated: int, roles_created: int, sod_created: int} */
    public static function run(): array
    {
        $now = now();
        $added = $updated = $deprecated = 0;
        $existing = DB::table('ops_permissions')->get()->keyBy('perm_key');
        foreach (Catalog::all() as $i => $p) {
            $row = ['name' => $p['name'], 'level' => $p['level'], 'menu' => $p['menu'], 'group_key' => $p['group'], 'sort' => $i, 'deprecated_at' => null];
            $old = $existing[$p['key']] ?? null;
            if ($old === null) {
                DB::table('ops_permissions')->insert($row + ['perm_key' => $p['key'], 'created_at' => $now, 'updated_at' => $now]);
                $added++;
            } elseif ($old->name !== $row['name'] || (int) $old->level !== $row['level'] || $old->menu !== $row['menu'] || $old->group_key !== $row['group_key']
                || (int) $old->sort !== $i || $old->deprecated_at !== null) {
                DB::table('ops_permissions')->where('id', $old->id)->update($row + ['updated_at' => $now]);
                $updated++;
            }
        }
        $keys = Catalog::keys();
        $deprecated = DB::table('ops_permissions')->whereNotIn('perm_key', $keys)->whereNull('deprecated_at')->update(['deprecated_at' => $now, 'updated_at' => $now]);

        $rolesCreated = 0;
        foreach (BuiltinRoles::all() as $code => $def) {
            if (DB::table('ops_roles')->where('code', $code)->exists()) {
                continue;
            }
            DB::transaction(function () use ($code, $def, $now, &$rolesCreated): void {
                $id = (int) DB::table('ops_roles')->insertGetId([
                    'code' => $code, 'name' => $def['name'], 'description' => $def['description'], 'builtin' => true, 'version' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($code !== BuiltinRoles::SUPER) {
                    $rows = array_map(fn (string $k) => ['role_id' => $id, 'perm_key' => $k], BuiltinRoles::expand($code));
                    foreach (array_chunk($rows, 200) as $chunk) {
                        DB::table('ops_role_permissions')->insert($chunk);
                    }
                }
                $rolesCreated++;
            });
        }

        $sodCreated = 0;
        foreach (SodChecker::DEFAULT_RULES as $code => $r) {
            if (DB::table('ops_sod_rules')->where('code', $code)->exists()) {
                continue;
            }
            DB::table('ops_sod_rules')->insert([
                'code' => $code, 'name' => $r['name'], 'level' => $r['level'], 'left' => json_encode($r['left']), 'right' => json_encode($r['right']),
                'enabled' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $sodCreated++;
        }

        return ['added' => $added, 'updated' => $updated, 'deprecated' => $deprecated, 'roles_created' => $rolesCreated, 'sod_created' => $sodCreated];
    }
}
