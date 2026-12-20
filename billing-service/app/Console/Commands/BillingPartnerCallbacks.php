<?php

namespace App\Console\Commands;

use App\Billing\Partner\PartnerCallbackService;
use Illuminate\Console\Command;

/** 每分钟：补发支付结果回调 partner-service（product/13 H2），失败按退避重试，用完次数标 DEAD 并告警 */
class BillingPartnerCallbacks extends Command
{
    protected $signature = 'billing:partner-callbacks {--limit=100}';

    protected $description = '补发 / 重试给 partner-service 的支付结果回调';

    public function handle(PartnerCallbackService $callbacks): int
    {
        $r = $callbacks->dispatchLocked(max(1, (int) $this->option('limit')));
        if ($r === null) {
            $this->line('上一轮还在跑，跳过');

            return self::SUCCESS;
        }
        if ((string) config('billing.partner.callback_url') === '') {
            $this->warn('BILLING_PARTNER_CALLBACK_URL 没配置：回调只排队，不发送');
        }
        $this->info("sent={$r['sent']} failed={$r['failed']} dead={$r['dead']}");

        return self::SUCCESS;
    }
}
