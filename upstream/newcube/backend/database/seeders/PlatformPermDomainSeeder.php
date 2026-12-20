<?php

namespace Database\Seeders;

use App\Models\PlatformPermDomain;
use Illuminate\Database\Seeder;

/**
 * 管理员权限配置页签域（一期仅 2 行，与前端写死 tab 对齐）。
 *
 * 平台主库：newcube（backend）。
 * 执行：php artisan db:seed --class=Database\\Seeders\\PlatformPermDomainSeeder
 */
class PlatformPermDomainSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->rows() as $row) {
            PlatformPermDomain::query()->updateOrCreate(
                ['domain_key' => $row['domain_key']],
                $row
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return [
            [
                'domain_key' => 'cloud',
                'name' => '云平台系统',
                'icon' => 'menu-platform-manage',
                'sort_order' => 10,
                'status' => 1,
            ],
            [
                'domain_key' => 'basic',
                'name' => '基础设置',
                'icon' => 'menu-basic-settings',
                'sort_order' => 20,
                'status' => 1,
            ],
        ];
    }
}
