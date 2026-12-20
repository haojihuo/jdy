<?php

namespace App\Console\Commands;

use App\Billing\CompanyRegistry;
use App\Billing\SubscriptionService;
use App\Billing\Upstream\UpstreamClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 存量企业迁移（D4）：
 *   - 上游当前套餐是 UNLIMITED(100) 的企业 → 内部无限版 INTERNAL，永不过期（上游已经在 100 上，不再写回，直接记为已同步）；
 *   - 平台企业（BILLING_PLATFORM_COMPANY_IDS）→ 只打 is_platform 标记，不建订阅；
 *   - 其他企业不动：第一次被问到时自动开免费版（lazy）。
 * 幂等：已经是 INTERNAL 的跳过；已经有付费订阅的不覆盖（打印出来人工看）。
 * company-service 列不出来时可以用 --ids=1,2,3 手工给。
 */
class BillingMigrateExisting extends Command
{
    protected $signature = 'billing:migrate-existing {--dry-run : 只打印不写} {--ids= : 逗号分隔的企业号（代替问 company-service）} {--plan-id= : 上游「无限」套餐 id，默认 BILLING_LEGACY_UNLIMITED_PLAN_ID}';

    protected $description = '存量企业迁移：UNLIMITED(100) → INTERNAL 永不过期；平台企业豁免；其余首次查询自动开免费版';

    public function handle(UpstreamClient $upstream, SubscriptionService $subs, CompanyRegistry $companies): int
    {
        $dry = (bool) $this->option('dry-run');
        $planId = (int) ($this->option('plan-id') ?: config('billing.legacy_unlimited_plan_id'));

        foreach ((array) config('billing.platform_company_ids') as $pid) {
            $this->line("platform company {$pid}: exempt");
            if (! $dry) {
                $companies->settings((int) $pid);
                DB::table('company_settings')->where('company_id', (int) $pid)->update(['is_platform' => true, 'updated_at' => now()]);
            }
        }

        $ids = [];
        if ($this->option('ids')) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('ids')))));
        } else {
            try {
                $page = 1;
                do {
                    $r = $upstream->listCustomers($planId, $page, 100);
                    foreach ($r['items'] as $it) {
                        if ((int) ($it['plan_id'] ?? 0) === $planId) {
                            $ids[] = (int) $it['company_id'];
                        }
                    }
                    $page++;
                } while (count($r['items']) === 100 && $page < 1000);
            } catch (Throwable $e) {
                $this->error('问 company-service 失败：'.$e->getMessage().'；可以用 --ids= 手工给企业号');

                return self::FAILURE;
            }
        }

        $internal = DB::table('editions')->where('code', 'INTERNAL')->first();
        $internalPlan = $internal?->upstream_plan_id ? (int) $internal->upstream_plan_id : $planId;
        $migrated = 0;
        $skipped = 0;
        foreach (array_unique($ids) as $cid) {
            if (in_array($cid, (array) config('billing.platform_company_ids'), true)) {
                $this->line("{$cid}: platform, skip");
                $skipped++;

                continue;
            }
            $sub = $subs->find($cid);
            if ($sub !== null && $sub->edition_code === 'INTERNAL') {
                $this->line("{$cid}: already INTERNAL");
                $skipped++;

                continue;
            }
            if ($sub !== null && $sub->edition_code !== 'FREE') {
                $this->warn("{$cid}: already on {$sub->edition_code}, not overwritten");
                $skipped++;

                continue;
            }
            $this->line("{$cid}: → INTERNAL (never expires)".($dry ? ' [dry-run]' : ''));
            if (! $dry) {
                $subs->assign($cid, 'INTERNAL', null, null, 0, '存量迁移：上游 UNLIMITED('.$planId.')', 'MIGRATION');
                // 上游本来就在无限套餐上，不需要写回
                DB::table('subscriptions')->where('company_id', $cid)->update([
                    'upstream_plan_id' => $internalPlan, 'upstream_sync_status' => 'OK', 'upstream_synced_at' => now(), 'upstream_sync_error' => null,
                ]);
            }
            $migrated++;
        }
        $this->info("migrated={$migrated} skipped={$skipped} total=".count(array_unique($ids)));

        return self::SUCCESS;
    }
}
