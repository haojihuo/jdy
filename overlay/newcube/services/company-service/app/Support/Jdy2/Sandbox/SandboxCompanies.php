<?php

namespace App\Support\Jdy2\Sandbox;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：「这家企业是不是沙箱」的判定（读主库 jdy2_sandbox_companies，缓存 60 秒；不用进程内静态缓存——同一进程跑多个请求 / 测试时会串）。
 * 已销毁的沙箱也算沙箱（企业行还在，不能让它重新出现在客户列表里）。
 */
class SandboxCompanies
{
    public const TABLE = 'jdy2_sandbox_companies';

    public static function isSandbox(int $companyId): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        try {
            $hit = (bool) Cache::remember('jdy2:sandbox-company:'.$companyId, 60, static fn () => Schema::hasTable(self::TABLE)
                && DB::table(self::TABLE)->where('company_id', $companyId)->exists());
        } catch (Throwable) {
            // 查不到时按「不是沙箱」处理：守卫只是额外收紧，失败放行等于上游原样行为
            $hit = false;
        }

        return $hit;
    }

    public static function forget(int $companyId): void
    {
        Cache::forget('jdy2:sandbox-company:'.$companyId);
    }
}
