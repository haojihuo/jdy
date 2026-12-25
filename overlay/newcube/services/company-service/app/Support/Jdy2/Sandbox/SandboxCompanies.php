<?php

namespace App\Support\Jdy2\Sandbox;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：「这家企业是不是沙箱」的判定（读主库 jdy2_sandbox_companies，缓存 60 秒；不用进程内静态缓存——同一进程跑多个请求 / 测试时会串）。
 * 已销毁的沙箱也算沙箱（企业行还在，不能让它重新出现在客户列表里）。
 */
class SandboxCompanies
{
    public const TABLE = 'jdy2_sandbox_companies';

    /** 开始拆之前先写上的状态：从这一刻起不允许再给它建库 */
    public const DESTROYING = 'destroying';

    /** 沙箱企业的编码前缀（建沙箱时写的），登记表读不到时靠它认 */
    public const CODE_PREFIX = 'sbx-';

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

    /**
     * 这家企业是不是「正在拆 / 已经拆掉」的沙箱。建库入口用，现查登记表，不走上面那份 60 秒缓存。
     * 返回 null = 登记表读不到（和「不是」分开：调用方要告警，不能悄悄放过）。找不到这张表也算读不到：
     * 账号没权限、表被换成视图时，hasTable 同样回 false，分不出是没装过还是坏了。
     */
    public static function isGone(int $companyId): ?bool
    {
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return null;
            }

            return DB::table(self::TABLE)->where('company_id', $companyId)
                ->where(static fn ($q) => $q->whereNotNull('destroyed_at')->orWhere('status', self::DESTROYING))->exists();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 不许再给已拆 / 正在拆的沙箱建库、建表。登记表读不到时，只挡编码是沙箱前缀的，真企业照常。
     *
     * @throws RuntimeException
     */
    public static function assertBuildable(int $companyId): void
    {
        $gone = self::isGone($companyId);
        if ($gone === null) {
            $gone = str_starts_with((string) DB::table('companies')->where('id', $companyId)->value('code'), self::CODE_PREFIX);
            Log::warning('jdy2.sandbox.registry_unreadable', ['company_id' => $companyId, 'refused' => $gone]);
        }
        if ($gone) {
            throw new RuntimeException('jdy2 sandbox destroyed');
        }
    }

    /**
     * 登记里写的企业，是不是真为这张委托单建的：建沙箱时企业编码写成「sbx-委托号-随机」，企业主表里要对得上。
     * 登记的企业号被改成别家时，靠这一句挡住，不会照着去拆真企业。查询出错往外抛，不当成「是」。
     */
    public static function matches(int $companyId, int $delegationId): bool
    {
        return str_starts_with((string) DB::table('companies')->where('id', $companyId)->value('code'), self::CODE_PREFIX.$delegationId.'-');
    }

    public static function forget(int $companyId): void
    {
        Cache::forget('jdy2:sandbox-company:'.$companyId);
    }
}
