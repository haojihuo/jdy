<?php

namespace App\Release;

use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Jdy2\Release\HoldsEndpoint;

/** 安装器：还没到最终状态的任务（安装、升级、卸载、清残留、委托发布）。目标企业、沙箱企业、被锁的企业都算。 */
class ReleaseHoldsController extends HoldsEndpoint
{
    protected function counts(int $companyId): array
    {
        return ['INSTALLING' => DB::table('installer_tasks')->whereNotIn('status', Task::FINAL)
            ->where(static fn ($q) => $q->where('company_id', $companyId)->orWhere('sandbox_company_id', $companyId)->orWhere('lock_company_id', $companyId))->count()];
    }
}
