<?php

namespace App\Console\Commands;

use App\Rbac\PermissionSync;
use Illuminate\Console\Command;

/** 权限点字典 + 内置角色 + SoD 规则入库（幂等；36-ops-service.sh 每次跑） */
class SyncPermissionsCommand extends Command
{
    protected $signature = 'ops:sync-permissions';

    protected $description = '把 App\Rbac\Catalog 的权限点、内置角色、职责分离规则同步进库（幂等）';

    public function handle(): int
    {
        $r = PermissionSync::run();
        $this->info(sprintf('权限点：新增 %d、更新 %d、废弃 %d；内置角色新建 %d；SoD 规则新建 %d', $r['added'], $r['updated'], $r['deprecated'], $r['roles_created'], $r['sod_created']));

        return self::SUCCESS;
    }
}
