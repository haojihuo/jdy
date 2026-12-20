<?php

namespace App\Modules\License\Fulfillers;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\License\Services\Licenses;
use App\Modules\Trade\Contracts\LineFulfiller;
use App\Modules\Trade\Services\OrderLines;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * ENTITLE 行（续费、升档 / 加席位、更新服务 ADDON/update）：改授权 → 行「已开通」→「已交付」。
 * 行 meta：{action: RENEW|CHANGE|UPDATE_SERVICE, license_id, sku_id?, seats?}，由 License\Services\Renewals 组好（服务端算，不收前端）。
 * 幂等：Licenses::extend 按 sourceRef（ol:<订单>:<行>）只生效一次；CHANGE / UPDATE_SERVICE 记 lic_events 防重。
 */
final class EntitleFulfiller implements LineFulfiller
{
    public function __construct(private readonly Licenses $licenses, private readonly Catalog $catalog, private readonly OrderLines $lines) {}

    public function start(object $line, object $order): void
    {
        $meta = Clock::decode($line->meta);
        $lid = (int) ($meta['license_id'] ?? $order->renew_license_id ?? 0);
        $l = DB::table('lic_licenses')->where('id', $lid)->where('company_id', $order->company_id)->first() ?? throw MarketException::licenseNotFound();
        $ref = 'ol:'.$order->order_no.':'.$line->line_no;
        $done = DB::table('lic_events')->where('license_id', $lid)->where('reason', $ref)->exists();
        $sku = $this->catalog->sku((int) $line->sku_id);
        switch ($meta['action'] ?? 'RENEW') {
            case 'RENEW':
                $months = (int) ($sku['period_months'] ?? $l->period_months ?? 12) * max(1, $sku['pricing_mode'] === 'PER_SEAT' ? 1 : (int) $line->qty);
                $from = Clock::parse($l->expires_at);
                $base = $from !== null && $from->greaterThan(Clock::now()) ? $from : Clock::now();
                if (! $done) {
                    DB::table('mkt_order_lines')->where('id', $line->id)->update(['meta' => json_encode($meta + ['prev_expires_at' => $l->expires_at], JSON_UNESCAPED_UNICODE)]);
                    if ($l->type === 'TRIAL') {
                        DB::table('lic_licenses')->where('id', $lid)->update(['type' => 'SUBSCRIPTION', 'sku_id' => $line->sku_id, 'period_months' => $sku['period_months'] ?? null, 'updated_at' => now()]);
                    }
                }
                $until = $base->addMonths($months);
                $cap = Clock::parse($meta['cap_until'] ?? null); // K7：商品锁定期续费最多到伙伴售后义务期末（MS2 LockedRenewal）
                $to = $cap !== null && $cap->lessThan($until) ? $cap : $until;
                $to = $from !== null && $from->greaterThan($to) ? $from : $to; // MA 复核：截到义务期末也不能把现有到期往前缩
                $this->licenses->extend($lid, $to->format('Y-m-d H:i:s'), $ref);
                break;
            case 'CHANGE':
                // 改授权和记事件要一起成功：事件是「做过了」的依据，只成一半的话重试会再做一遍
                $done || DB::transaction(function () use ($meta, $sku, $l, $lid, $ref) {
                    $upd = ['updated_at' => now()];
                    if (! empty($meta['sku_id'])) {
                        $upd['sku_id'] = (int) $meta['sku_id'];
                        $upd['edition'] = $sku['edition'] ?? $l->edition;
                    }
                    if (isset($meta['seats'])) {
                        $upd['seats'] = (int) $meta['seats'];
                    }
                    DB::table('lic_licenses')->where('id', $lid)->update($upd);
                    $this->licenses->event($lid, 'CHANGED', $l->state, $l->state, $ref, null, ['from' => ['sku_id' => $l->sku_id, 'seats' => $l->seats], 'to' => $meta]);
                    $this->licenses->bust((int) $l->company_id);
                });
                break;
            case 'UPDATE_SERVICE':
                $done || DB::transaction(function () use ($line, $l, $lid, $ref) {
                    $from = Clock::parse($l->update_until);
                    $base = $from !== null && $from->greaterThan(Clock::now()) ? $from : Clock::now();
                    DB::table('lic_licenses')->where('id', $lid)->update(['update_until' => $base->addMonths(12 * max(1, (int) $line->qty))->format('Y-m-d H:i:s'), 'updated_at' => now()]);
                    $this->licenses->event($lid, 'UPDATE_EXTENDED', $l->state, $l->state, $ref);
                });
                break;
            default:
                throw MarketException::validation(['action' => ['未知的权益动作']]);
        }
        $this->lines->mark((int) $line->id, 'ENTITLED', ['license_id' => $lid, 'reason' => (string) ($meta['action'] ?? 'RENEW')]);
        $this->lines->mark((int) $line->id, 'DELIVERED', ['reason' => '授权变更成功']);
    }

    /** 续费全额退：到期日退回续费前（只在续费行是最后一次延期时）；升档 / 更新服务退款只退钱，授权保持（由平台在售后里处理降档） */
    public function onRefund(object $line, int $refundCents, string $reason): void
    {
        $meta = Clock::decode($line->meta);
        if ($line->status !== 'REFUNDED' || ($meta['action'] ?? '') !== 'RENEW' || ! array_key_exists('prev_expires_at', $meta)) {
            return;
        }
        $lid = (int) ($meta['license_id'] ?? 0);
        $last = DB::table('lic_events')->where('license_id', $lid)->where('type', 'EXTENDED')->orderByDesc('id')->first();
        if ($last !== null && $last->reason === 'ol:'.$line->order_no.':'.$line->line_no) {
            DB::table('lic_licenses')->where('id', $lid)->update(['expires_at' => $meta['prev_expires_at'], 'updated_at' => now()]);
            $this->licenses->event($lid, 'RENEW_REFUNDED', null, null, $reason, null, ['restored_expires_at' => $meta['prev_expires_at']]);
            $this->licenses->bust((int) $line->company_id);
        }
    }
}
