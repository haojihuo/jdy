<?php

namespace App\Console\Commands;

use Database\Seeders\PlatformMenuTemplateSeeder;
use Database\Seeders\PlatformPermDomainSeeder;
use Illuminate\Console\Command;

/**
 * 一键执行阶段 0 平台菜单相关 seed（平台主库 newcube / backend）。
 *
 * 用法：php artisan menu:seed-platform
 */
class MenuSeedPlatformCommand extends Command
{
    protected $signature = 'menu:seed-platform';

    protected $description = 'Seed platform_perm_domain（2 行）+ platform_menu_template（与 /users/menu 对齐）';

    public function handle(): int
    {
        $this->info('Seeding platform_perm_domain...');
        $this->call('db:seed', ['--class' => PlatformPermDomainSeeder::class, '--force' => true]);

        $this->info('Seeding platform_menu_template...');
        $this->call('db:seed', ['--class' => PlatformMenuTemplateSeeder::class, '--force' => true]);

        $this->info('Done.');

        return self::SUCCESS;
    }
}
