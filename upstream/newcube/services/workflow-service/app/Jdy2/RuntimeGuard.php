<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（审计 Z-087、Z-114）：审批运行时的两处加固，由 patches.d/30-forms-workflow.mjs 在
 * ApprovalRuntimeService 里各插一行调用。
 *
 * 1. assertSystemExists：运行时每个接口都会先「表不存在就建四张 system_<id>_approval_* 表」，而 system_id 来自请求、
 *    只校验是正整数。登录成员随便传 system_id 就能在租户库里无限建空表。现在要建表之前先核对这个应用确实存在。
 *
 * 2. lockStart / releaseLocks：启流是「先查有没有在办的实例 → 没有就插入」，中间没有锁也没有唯一约束，
 *    同一张单并发提交两次会出现两条在办审批。现在用 MySQL 命名锁按「租户库 + 应用 + 表单实例」串行。
 *    锁加在租户连接上，withTenant 结束时显式释放（连接断开也会自动释放）。
 */
class RuntimeGuard
{
    /** 本次请求里是否拿过启流锁：只有拿过才需要在 withTenant 结束时发一条释放语句 */
    private static bool $holdsStartLock = false;

    public static function assertSystemExists(string $conn, int $systemId): void
    {
        // jdy2-close: runtime —— 已关闭 / 已删除的系统，审批的查看、发起、办理、催办都停
        if (($shut = \App\Support\Jdy2\SystemState::why($conn, $systemId)) !== null) {
            throw new \InvalidArgumentException($shut);
        }
        // 运行时表已经在了：说明这个应用以前合法地用过审批，这次不会新建表，不用再查
        if (Schema::connection($conn)->hasTable(ApprovalRuntimeSchema::instancesTable($systemId))) {
            return;
        }

        try {
            if (! Schema::connection($conn)->hasTable('system_apps')) {
                // 租户库里没有应用表（结构和预期不一样）：不拦，免得把审批整个拦死；记一条方便排查
                Log::warning('workflow.system_apps_table_missing', ['system_id' => $systemId]);

                return;
            }
            $exists = DB::connection($conn)->table('system_apps')->where('id', $systemId)->exists();
        } catch (\Throwable $e) {
            Log::warning('workflow.system_exists_check_failed', ['system_id' => $systemId, 'error' => $e->getMessage()]);

            return;
        }

        if (! $exists) {
            throw new \InvalidArgumentException('system_id not found');
        }
    }

    public static function lockStart(string $conn, int $systemId, string $formInstanceId): void
    {
        $wait = max(1, (int) config('jdy2_audit.start_lock_wait_seconds', 5));
        try {
            $db = (string) DB::connection($conn)->getDatabaseName();
            $name = 'jdy2:afstart:'.sha1($db.'|'.$systemId.'|'.$formInstanceId);
            $row = DB::connection($conn)->selectOne('SELECT GET_LOCK(?, ?) AS got', [$name, $wait], false);
            $got = (int) ($row->got ?? 0) === 1;
        } catch (\Throwable $e) {
            // 锁机制本身出问题时不拦启流：退回到加固前的行为，记一条
            Log::warning('workflow.start_lock_unavailable', ['system_id' => $systemId, 'error' => $e->getMessage()]);

            return;
        }

        self::$holdsStartLock = $got;
        if (! $got) {
            // 另一个请求正在给同一张单启流，而且几秒内没结束。让调用方重试，而不是冒险再起一条
            throw new \RuntimeException('approval start for this form instance is already in progress');
        }
    }

    public static function releaseLocks(string $conn): void
    {
        if (! self::$holdsStartLock) {
            return;
        }
        self::$holdsStartLock = false;
        try {
            DB::connection($conn)->selectOne('SELECT RELEASE_ALL_LOCKS() AS released', [], false);
        } catch (\Throwable) {
            // 紧接着就会断开连接，锁自然释放
        }
    }
}
