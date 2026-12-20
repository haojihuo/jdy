<?php

namespace App\Market\Support;

use App\Tenant\TenantConnections;

/**
 * K1：企业 definition_id → column_id（只读，首次用到时整表读一次），交给 Portabilizer 的 definition_column 选项，
 * 把适配器原始数据里的定义 id（单据转换规则的 source/target_definition_id）换成所在栏目的表单引用。
 * package_export（打包）和审核沙箱 G5 回环导出共用，两边换法一致才比得上。
 */
final class DefinitionColumns
{
    public static function resolver(TenantConnections $tenants, int $company): \Closure
    {
        $map = null;

        return static function (int $definitionId) use ($tenants, $company, &$map): ?int {
            if ($map === null) {
                $map = [];
                $db = $tenants->db($company);
                $t = $tenants->names()->definitions(0);
                if ($db->hasTable($t)) {
                    foreach ($db->select('SELECT id, column_id FROM '.$db->q($t)) as $r) {
                        $map[(int) $r['id']] = (int) $r['column_id'];
                    }
                }
            }

            return $map[$definitionId] ?? null;
        };
    }
}
