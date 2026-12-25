<?php

namespace App\Jdy2Billing;

use App\Models\DfFlow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：数据工厂的三个计量项（契约 §3）。
 *   - data_factory_cards（STOCK）：卡片（数据流）数，改读 billing 权益；billing 不可用回落上游（company-service 的套餐额度）；
 *   - df_runs（FLOW）：每次运行（手动、定时、重跑）建运行记录时先问额度，事务提交后再记一笔（运行号做幂等键）；
 *   - df_min_schedule_minutes（CAP，越小越好）：启用定时时的调度间隔。
 * 调用点都由 patches.d/50-billing-services.mjs 在上游方法里各插一行。
 */
final class DataFactoryQuota
{
    /**
     * DataFactoryCardQuotaService::usage() 开头：返回与上游同形状的数组；null = 回落上游。
     *
     * @return array{used: int, limit: int, can_create: bool, unlimited: bool, message: string|null}|null
     */
    public static function cardUsage(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        $limit = BillingGate::effectiveLimit($companyId, 'data_factory_cards');
        if ($limit === null) {
            return null;
        }
        $used = (int) DfFlow::query()->where('company_id', $companyId)->count();
        if ($limit < 0) {
            return ['used' => $used, 'limit' => PHP_INT_MAX, 'can_create' => true, 'unlimited' => true, 'message' => null];
        }
        $can = $used < $limit;

        return [
            'used' => $used,
            'limit' => $limit,
            'can_create' => $can,
            'unlimited' => false,
            'message' => $can ? null : sprintf('数据流数量已达到当前套餐上限（%d个），请删除现有数据流或升级套餐', $limit),
        ];
    }

    /** DataFactoryCardQuotaService::assertCanCreateCard() 开头：true 放行；抛 BillingDenied；false 回落上游。 */
    public static function allowsNewCard(int $companyId): bool
    {
        $limit = BillingGate::effectiveLimit($companyId, 'data_factory_cards');
        if ($limit === null) {
            return false;
        }
        if ($limit < 0) {
            return true;
        }
        $current = (int) DfFlow::query()->where('company_id', $companyId)->lockForUpdate()->count();

        return BillingGate::stock($companyId, 'data_factory_cards', $current) === true;
    }

    /**
     * FlowRunnerService::newRunRecord() 里、生成运行号之后：真正要跑的运行（pending / running）记一次 df_runs。
     * 「被拦下」的运行记录（failed）不算。
     *
     * 手动运行和定时回调都是在上游的 DB::transaction 里建运行记录的，所以分两步：
     *   1. 事务里只问不扣（BillingGate::flow）：额度不够、又不能续用 → 拒；
     *   2. 记账挂到事务提交之后（DB::afterCommit；不在事务里时立即执行），走不带 strict 的 record：
     *      事务回滚（冲突、建记录失败）就不记，不会出现「没跑却扣了次数」。
     * 被拒时：
     *   - 定时回调（pending 且没有操作人）：不抛异常，把这条运行记录改成 failed 落库。上游照常推进 next_run_at，
     *     队列 worker 遇到 failed 直接跳过——不会每分钟带着同一个到期调度反复撞 billing；
     *   - 手动运行、命令行定时（running）：抛 BillingDenied，前端收到 402 原文；命令行那条路上游会捕获并推进 next_run_at。
     * billing 不可用：放行，记账进待补账（D11）。
     *
     * $initialStatus 按引用传入（补丁里传的是 newRunRecord 的局部变量），只在上面那种定时回调被拒时改成 failed。
     */
    public static function consumeRun(?int $companyId, int $flowId, string $runNo, string &$initialStatus, ?int $operatorUserId): void
    {
        if ($companyId === null || $companyId <= 0 || ! in_array($initialStatus, ['pending', 'running'], true)) {
            return;
        }
        \App\Release\CompanyFrozen::check($companyId); // jdy2-freeze: run
        $userId = (int) ($operatorUserId ?? 0);
        try {
            BillingGate::flow($companyId, 'df_runs', 1, $userId);
        } catch (BillingDenied $e) {
            if ($initialStatus === 'pending' && $operatorUserId === null) {
                Log::warning('jdy2_billing.df_run_denied_scheduled', ['company_id' => $companyId, 'flow_id' => $flowId, 'run_no' => $runNo, 'code' => $e->body['code'] ?? null]);
                $initialStatus = 'failed';

                return;
            }

            throw $e;
        }

        DB::afterCommit(static function () use ($companyId, $flowId, $runNo, $userId): void {
            BillingGate::record($companyId, 'df_runs', 1, 'df_run:'.$runNo, $userId, [
                'ref_type' => 'df_flow',
                'ref_id' => (string) $flowId,
            ]);
        });
    }

    /** FlowScheduleService::save() 里、算下次运行时间之前：启用定时时检查间隔不短于套餐允许的最短间隔。 */
    public static function assertScheduleInterval(?int $companyId, bool $enabled, ?string $preset, ?string $cron, ?int $operatorUserId = null): void
    {
        if (! $enabled || $companyId === null || $companyId <= 0) {
            return;
        }
        $minutes = self::intervalMinutes((string) $preset, (string) $cron);
        if ($minutes === null) {
            return;
        }
        BillingGate::cap($companyId, 'df_min_schedule_minutes', $minutes, (int) ($operatorUserId ?? 0));
    }

    /**
     * 预设 / cron 的大致最短间隔（分钟）。认不出来返回 null（不拦，cron 合法性由审计 Z-085 的检查管）。
     */
    public static function intervalMinutes(string $preset, string $cron): ?int
    {
        $preset = trim($preset);
        $fixed = [
            'every_5m' => 5, 'every_10m' => 10, 'every_30m' => 30, 'hourly' => 60,
            'daily_1' => 1440, 'daily_2' => 1440, 'weekly_mon_1' => 10080,
        ];
        if (isset($fixed[$preset])) {
            return $fixed[$preset];
        }
        if ($preset !== 'custom') {
            return null;
        }
        $f = preg_split('/\s+/', trim($cron)) ?: [];
        if (count($f) < 5) {
            return null;
        }
        [$min, $hour] = [$f[0], $f[1]];
        if ($min === '*') {
            return 1;
        }
        if (preg_match('#^\*/(\d+)$#', $min, $m) === 1) {
            return max(1, (int) $m[1]);
        }
        if (str_contains($min, ',') || str_contains($min, '-')) {
            return max(1, intdiv(60, max(1, self::countField($min))));
        }
        // 分钟位是一个固定值：看小时位
        if ($hour === '*') {
            return 60;
        }
        if (preg_match('#^\*/(\d+)$#', $hour, $m) === 1) {
            return 60 * max(1, (int) $m[1]);
        }
        if (str_contains($hour, ',') || str_contains($hour, '-')) {
            return 60 * max(1, intdiv(24, max(1, self::countField($hour))));
        }

        return 1440;
    }

    private static function countField(string $field): int
    {
        $n = 0;
        foreach (explode(',', $field) as $part) {
            if (preg_match('/^(\d+)-(\d+)(?:\/(\d+))?$/', $part, $m) === 1) {
                $step = isset($m[3]) ? max(1, (int) $m[3]) : 1;
                $n += intdiv(max(0, (int) $m[2] - (int) $m[1]), $step) + 1;
            } else {
                $n++;
            }
        }

        return $n;
    }
}
