<?php

namespace App\Console\Commands;

use App\Rbac\BuiltinRoles;
use App\Rbac\Directory;
use App\Rbac\PermissionSync;
use App\Rbac\StaffMap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * F3 种子：平台企业现有超管 → 员工 + super_admin；现有管理员 → 员工 + platform_admin（过渡角色）。幂等：
 * 已是员工的人一律不动（包括停用 / 离职的；角色之后只走双审）。
 * 名单由 36-ops-service.sh 从 users 库只读查出后用参数传入（ops-service 不直连别的库）：
 *   php artisan ops:seed-staff --super=1,5 --admin=7,9 --names=1:张三,5:李四
 */
class SeedStaffCommand extends Command
{
    protected $signature = 'ops:seed-staff {--super= : 超管 user_id，逗号分隔} {--admin= : 管理员 user_id，逗号分隔} {--names= : user_id:名字，逗号分隔（可选）}';

    protected $description = '把平台企业现有超管 / 管理员登记为员工（幂等，已登记的不动）';

    public function handle(): int
    {
        PermissionSync::run();
        $names = [];
        foreach (array_filter(explode(',', (string) $this->option('names'))) as $pair) {
            [$id, $n] = array_pad(explode(':', $pair, 2), 2, '');
            if (ctype_digit(trim($id))) {
                $names[(int) $id] = $n;
            }
        }
        $created = 0;
        foreach (['super' => BuiltinRoles::SUPER, 'admin' => BuiltinRoles::PLATFORM_ADMIN] as $opt => $code) {
            $roleId = (int) DB::table('ops_roles')->where('code', $code)->value('id');
            foreach ($this->ids((string) $this->option($opt)) as $uid) {
                if (DB::table('ops_staff')->where('linked_user_id', $uid)->exists()) {
                    continue;
                }
                DB::transaction(function () use ($uid, $roleId, $names, &$created): void {
                    $sid = (int) DB::table('ops_staff')->insertGetId([
                        'linked_user_id' => $uid, 'name' => Directory::cleanName((string) ($names[$uid] ?? ''), $uid), 'status' => 'active',
                        'enrolled_via' => 'seed', 'roles_version' => 1, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('ops_staff_roles')->insert(['staff_id' => $sid, 'role_id' => $roleId, 'granted_by' => null, 'created_at' => now()]);
                    $created++;
                });
            }
        }
        StaffMap::write();
        $this->info("员工种子：新登记 {$created} 人（已登记的不动）；在职超级管理员 ".Directory::activeSuperCount().' 人');

        return self::SUCCESS;
    }

    /** @return list<int> */
    private function ids(string $csv): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $csv)), fn ($i) => $i > 0)));
    }
}
