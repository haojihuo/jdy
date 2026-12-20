<?php

namespace App\Console\Commands;

use App\Billing\AlertService;
use App\Billing\SubscriptionService;
use App\Billing\Upstream\UpstreamSync;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 每天 00:10（北京时间）：到期进入宽限、宽限期满回落免费版、降级到期生效、试用到期、到期提醒。
 * 和读路径上的 lazy 推进走同一个 SubscriptionService::advance()，重复跑无害。
 */
class BillingLifecycle extends Command
{
    protected $signature = 'billing:lifecycle';

    protected $description = '订阅生命周期：到期、宽限、回落免费、降级生效、到期提醒';

    public function handle(SubscriptionService $subs, AlertService $alerts, UpstreamSync $sync): int
    {
        $now = now();
        $horizon = $now->copy()->addDays(max((array) config('billing.expiry_remind_days')) + 1);
        $advanced = 0;
        $reminded = 0;
        DB::table('subscriptions')->whereNotNull('expires_at')->where('expires_at', '<=', $horizon)->orderBy('id')
            ->chunkById(200, function ($rows) use ($subs, $alerts, $sync, $now, &$advanced, &$reminded): void {
                foreach ($rows as $row) {
                    $cid = (int) $row->company_id;
                    if ($subs->needsAdvance($row)) {
                        $after = DB::transaction(fn () => $subs->advance($cid));
                        $advanced++;
                        if ($after->upstream_sync_status === 'PENDING') {
                            $sync->syncCompany($cid);
                        }
                        $row = $after;
                    }
                    if ($row->expires_at === null) {
                        continue;
                    }
                    $expires = Carbon::parse($row->expires_at);
                    if ($row->status === 'GRACE') {
                        $alerts->raise($cid, 'WARN', 'GRACE', '套餐已到期，处于宽限期',
                            '宽限期到 '.Carbon::parse($row->grace_ends_at)->format('Y-m-d H:i').'，之后回落免费版（超出的数据不删，只禁止新增）。',
                            ['grace_ends_at' => $row->grace_ends_at], 'grace:'.$cid.':'.$now->format('Ymd'));
                        $reminded++;

                        continue;
                    }
                    $days = (int) ceil($now->diffInSeconds($expires, false) / 86400);
                    if (in_array($days, (array) config('billing.expiry_remind_days'), true)) {
                        $alerts->raise($cid, 'INFO', 'EXPIRING', '套餐还有 '.$days.' 天到期', '到期时间 '.$expires->format('Y-m-d H:i').'。',
                            ['expires_at' => $row->expires_at, 'days' => $days], 'expiring:'.$cid.':'.$expires->format('Ymd').':'.$days);
                        $reminded++;
                    }
                }
            });
        $this->info("advanced={$advanced} reminded={$reminded}");

        return self::SUCCESS;
    }
}
