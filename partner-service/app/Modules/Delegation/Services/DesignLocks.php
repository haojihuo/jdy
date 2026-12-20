<?php

namespace App\Modules\Delegation\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 生产设计锁（契约 §7、P5 §7）：「修改已有系统」委托进行中，客户生产里这些系统只能录数据、不能改结构。
 * G 包在沙箱克隆成功后调 lock()；发布成功 / 委托终止时本模块 unlock()。网关 Jdy2DelegationDesignLock 经
 * GET /internal/partner/design-locks?company_id 读（缓存 30 秒）。
 * 同一系统同一时刻只能被一张委托单锁（唯一索引 company_id + system_id + active_key）。
 */
class DesignLocks
{
    /**
     * @param  list<int>  $systemIds
     * @return array{locked: list<int>, conflicts: list<array{system_id:int, delegation_id:int}>}
     */
    public function lock(int $delegationId, int $customerCompanyId, array $systemIds): array
    {
        $locked = [];
        $conflicts = [];
        foreach (array_values(array_unique(array_filter(array_map('intval', $systemIds), static fn (int $v) => $v > 0))) as $sid) {
            $holder = DB::table('dlg_design_locks')->where('company_id', $customerCompanyId)->where('system_id', $sid)->where('active_key', 1)->first();
            if ($holder !== null) {
                if ((int) $holder->delegation_id === $delegationId) {
                    $locked[] = $sid; // 幂等

                    continue;
                }
                $conflicts[] = ['system_id' => $sid, 'delegation_id' => (int) $holder->delegation_id];

                continue;
            }
            try {
                DB::table('dlg_design_locks')->insert([
                    'company_id' => $customerCompanyId, 'system_id' => $sid, 'delegation_id' => $delegationId, 'active_key' => 1,
                    'locked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $locked[] = $sid;
            } catch (QueryException $e) {
                // 并发下另一张单刚锁上
                $other = (int) DB::table('dlg_design_locks')->where('company_id', $customerCompanyId)->where('system_id', $sid)->where('active_key', 1)->value('delegation_id');
                $conflicts[] = ['system_id' => $sid, 'delegation_id' => $other];
            }
        }
        if ($conflicts !== []) {
            Log::warning('delegation.design_lock_conflict', ['delegation_id' => $delegationId, 'conflicts' => $conflicts]);
        }
        if ($locked !== []) {
            app(GatewaySignal::class)->locksChanged($customerCompanyId, $delegationId); // W4：网关作废该企业的锁清单缓存
        }

        return ['locked' => $locked, 'conflicts' => $conflicts];
    }

    /** 释放这张委托单的全部锁（幂等） */
    public function unlock(int $delegationId): int
    {
        $company = (int) DB::table('dlg_design_locks')->where('delegation_id', $delegationId)->where('active_key', 1)->value('company_id');
        $n = DB::table('dlg_design_locks')->where('delegation_id', $delegationId)->where('active_key', 1)
            ->update(['active_key' => null, 'released_at' => now(), 'updated_at' => now()]);
        if ($n > 0 && $company > 0) {
            app(GatewaySignal::class)->locksChanged($company, $delegationId); // W4
        }

        return $n;
    }

    public function isLocked(int $companyId, int $systemId): bool
    {
        return DB::table('dlg_design_locks')->where('company_id', $companyId)->where('system_id', $systemId)->where('active_key', 1)->exists();
    }

    /** 超管 / 平台强制解锁：只解这一把，委托单打 conflict_risk 标记（发布预检时会按冲突处理） */
    public function forceUnlock(int $lockId, int $operatorId, string $reason): ?object
    {
        $lock = DB::table('dlg_design_locks')->where('id', $lockId)->where('active_key', 1)->first();
        if ($lock === null) {
            return null;
        }
        DB::table('dlg_design_locks')->where('id', $lockId)->update([
            'active_key' => null, 'released_at' => now(), 'force_unlocked_by' => $operatorId,
            'force_unlock_reason' => mb_substr($reason, 0, 255), 'updated_at' => now(),
        ]);
        app(GatewaySignal::class)->locksChanged((int) $lock->company_id, (int) $lock->delegation_id); // W4

        return $lock;
    }

    /** @return list<array<string, mixed>> */
    public function activeFor(int $companyId): array
    {
        return DB::table('dlg_design_locks as l')->join('dlg_delegations as d', 'd.id', '=', 'l.delegation_id')
            ->where('l.company_id', $companyId)->where('l.active_key', 1)
            ->orderBy('l.system_id')
            ->get(['l.id', 'l.system_id', 'l.delegation_id', 'd.no', 'l.locked_at', 'd.deliver_by', 'd.access_expires_at'])
            ->map(static fn ($r) => [
                'lock_id' => (int) $r->id,
                'system_id' => (int) $r->system_id,
                'delegation_id' => (int) $r->delegation_id,
                'delegation_no' => (string) $r->no,
                'locked_at' => $r->locked_at,
                'expected_end_at' => $r->deliver_by ?? $r->access_expires_at,
            ])->all();
    }
}
