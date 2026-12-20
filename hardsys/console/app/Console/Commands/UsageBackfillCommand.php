<?php

namespace App\Console\Commands;

use App\Billing\UsageReporter;
use App\Models\HsModelCall;
use App\Models\HsSystem;
use Illuminate\Console\Command;

/**
 * hs:usage-backfill —— 把还没记进企业 AI 额度账本的模型调用补报给 ai-service。
 *   默认只补「有 company_id、billed_at 为空、status=ok」的行（记账时 ai-service 不可达留下的）。
 *   --derive-company   没有 company_id 的旧行（记账功能上线前的）按 system_id → hs_systems.company_id 补上后一起报（记到发生当月）。
 *   --since=2026-10-01 只看这个时间之后的；--limit=N；--dry-run 只统计不发。
 */
class UsageBackfillCommand extends Command
{
    protected $signature = 'hs:usage-backfill {--derive-company} {--since=} {--limit=5000} {--dry-run}';

    protected $description = '把未记账的模型调用补报到 ai-service 的企业 AI 额度账本';

    public function handle(UsageReporter $reporter): int
    {
        if (! $reporter->enabled() && ! $this->option('dry-run')) {
            $this->error('记账未启用：AI_INTERNAL_TOKEN / ATOMIC_AI_URL 未配置');

            return self::FAILURE;
        }
        $q = HsModelCall::query()->where('status', 'ok')->whereNull('billed_at')->orderBy('id')->limit((int) $this->option('limit'));
        if ($this->option('since')) {
            $q->where('created_at', '>=', (string) $this->option('since'));
        }
        if ($this->option('derive-company')) {
            $q->where(fn ($w) => $w->whereNotNull('company_id')->orWhereNotNull('system_id'));
        } else {
            $q->whereNotNull('company_id');
        }
        $companies = HsSystem::query()->pluck('company_id', 'id')->all();
        $n = 0;
        $skipped = 0;
        $failed = 0;
        $points = 0.0;
        foreach ($q->cursor() as $call) {
            if ((int) $call->company_id <= 0) {
                $cid = (int) ($companies[(int) $call->system_id] ?? 0);
                if ($cid <= 0) {
                    $skipped++;

                    continue;
                }
                if (! $this->option('dry-run')) {
                    $call->forceFill(['company_id' => $cid])->save();
                } else {
                    $call->company_id = $cid;
                }
            }
            if ($this->option('dry-run')) {
                $n++;

                continue;
            }
            $p = $reporter->report($call);
            if ($p === null) {
                $failed++;
            } else {
                $n++;
                $points += $p;
            }
        }
        $this->info(sprintf('%s %d 条%s，跳过 %d（无企业），失败 %d', $this->option('dry-run') ? '待补报' : '已补报', $n, $this->option('dry-run') ? '' : sprintf('，合计 %.1f 点', $points), $skipped, $failed));

        return self::SUCCESS;
    }
}
