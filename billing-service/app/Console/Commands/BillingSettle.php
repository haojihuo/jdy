<?php

namespace App\Console\Commands;

use App\Billing\SettleService;
use App\Billing\Upstream\UpstreamSync;
use App\Billing\UsageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** 每分钟：按量结算、释放过期预留、清过期并发槽、重试写回上游 */
class BillingSettle extends Command
{
    protected $signature = 'billing:settle {--no-sync : 不重试写回上游}';

    protected $description = '按量结算（赠送金 → 现金，整分，余数结转）、过期赠送金扣回、释放过期预留、清过期并发槽、重试写回上游';

    public function handle(SettleService $settle, UsageService $usage, UpstreamSync $sync): int
    {
        // 上一轮还没跑完就不叠着跑（锁 5 分钟自动过期）
        $lock = Cache::lock('billing:settle', 300);
        if (! $lock->get()) {
            $this->line('上一轮还在跑，跳过');

            return self::SUCCESS;
        }
        try {
            $released = $usage->releaseExpired();
            // 过期赠送金扣回（复核 P2-2）
            $giftExpired = app(\App\Billing\WalletService::class)->expireDueGifts();
            $slots = DB::table('concurrency_slots')->where('expires_at', '<=', now())->delete();
            $settled = $settle->settleAll();
            $synced = $this->option('no-sync') ? 0 : $sync->syncPending();
            // 顺带补发 partner-service 回调（product/13 H2；也有单独的 billing:partner-callbacks，两边共用一把锁不会重复发）
            $cb = $this->option('no-sync') ? null : app(\App\Billing\Partner\PartnerCallbackService::class)->dispatchLocked(50);
            // 应用市场：补发 market 回调 / 套餐赠品 / 伙伴事件（product/15；单独的 billing:market-outbox 共用同一把锁）
            $mo = $this->option('no-sync') ? null : app(\App\Billing\Market\MarketOutbox::class)->dispatchLocked(50);
            $this->info("released={$released} gift_expired_cents={$giftExpired} slots={$slots} settled={$settled} upstream_retried={$synced}"
                .($cb !== null ? " partner_callbacks_sent={$cb['sent']} failed={$cb['failed']} dead={$cb['dead']}" : '')
                .($mo !== null ? " market_outbox_sent={$mo['sent']} failed={$mo['failed']} dead={$mo['dead']}" : ''));
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
