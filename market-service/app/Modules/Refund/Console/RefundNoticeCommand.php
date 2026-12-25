<?php

namespace App\Modules\Refund\Console;

use App\Modules\Refund\Services\RefundNotice;
use App\Support\MarketException;
use Illuminate\Console\Command;

/** 人工执行，不进定时任务：先不带参数看条数，确认后再 --send --expect=条数 */
final class RefundNoticeCommand extends Command
{
    protected $signature = 'market:refund-notice {--send : 真的发} {--expect= : 看名单时的条数，对不上就不发}';

    protected $description = '给收过「联系平台客服」的客户补发一次「可以自己申请退款」';

    public function handle(RefundNotice $svc): int
    {
        try {
            if (! $this->option('send')) {
                $p = $svc->plan();
                $this->line(json_encode(['要发' => count($p['send']), '不发' => (object) $p['skipped'], '订单' => array_column($p['send'], 'order_no')], JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            if (! ctype_digit((string) $this->option('expect'))) {
                $this->error('要带上 --expect=条数');

                return self::FAILURE;
            }
            $this->line(json_encode(['发了' => $svc->send((int) $this->option('expect'))], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (MarketException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
