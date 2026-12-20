<?php

namespace App\Modules\Service\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * K7（总控补充 ②）：商品因伙伴退出 / 清退被锁（LOCKED）期间，已购客户的托管订阅可以续费，但最多续到伙伴售后义务期末。
 * 由 MA 的 License\Services\Renewals::renew 在商品 LOCKED 时调用（见 MS2 交接单「MA 改动行」）：
 *   allow() 返回 null = 不允许（沿用原提示）；否则 {cap_until, fixed_amount_cents?}：
 *     cap_until          写进续费行 meta，EntitleFulfiller 续期时取 min(正常到期, cap_until)
 *     fixed_amount_cents 被截短时按天折算的应付（标价 × 实得天数 / 正常天数，向上取整到分）；未截短不给，照常定价
 * 义务期末来自 partner.membership.exited|cleared 事件的 obligation_end_at（本模块 mkv_seller_exits 登记；paused 不算退出，不放开续费）。
 * 续费交付后 copy_convert_at 按新到期重排（onRenewDelivered）。
 */
final class LockedRenewal
{
    public function obligationEnd(int $subjectId): ?string
    {
        $row = DB::table('mkv_seller_exits')->where('subject_id', $subjectId)->first();

        return $row !== null && in_array($row->action, ['exited', 'cleared'], true) ? $row->obligation_end_at : null;
    }

    /** @return array{cap_until: string, fixed_amount_cents?: int}|null */
    public function allow(object $l, array $p, array $sku, int $qty): ?array
    {
        if (($p['status'] ?? null) !== 'LOCKED' || $l->mode !== 'MANAGED' || $l->type !== 'SUBSCRIPTION' || $l->converted_at !== null) {
            return null;
        }
        $end = $this->obligationEnd((int) ($p['owner_partner_id'] ?? 0));
        $cap = $end !== null ? Clock::parse($end) : null;
        $now = Clock::now();
        if ($cap === null || $cap->lessThanOrEqualTo($now)) {
            return null;
        }
        $from = Clock::parse($l->expires_at);
        $base = $from !== null && $from->greaterThan($now) ? $from : $now;
        if ($cap->lessThanOrEqualTo($base->addDay())) {
            return null; // 当前到期已到（或差不到一天到）义务期末
        }
        $months = (int) ($sku['period_months'] ?? $l->period_months ?? 12) * max(1, $sku['pricing_mode'] === 'PER_SEAT' ? 1 : $qty);
        $full = $base->addMonths($months);
        $out = ['cap_until' => $cap->format('Y-m-d H:i:s')];
        if ($cap->lessThan($full)) {
            $price = (int) $sku['list_price_cents'] * max(1, $qty);
            $days = max(1, (int) $base->diffInDays($full));
            $got = max(1, (int) ceil($base->diffInHours($cap) / 24));
            $out['fixed_amount_cents'] = (int) ceil($price * min($got, $days) / $days);
        }

        return $out;
    }

    /** 续费行交付后：转副本排期 = min(新到期, 义务期末) − 30 天（同 MA PartnerLifecycle 的口径） */
    public function onRenewDelivered(array $evt): void
    {
        if (($evt['to'] ?? null) !== 'DELIVERED') {
            return;
        }
        $line = DB::table('mkt_order_lines')->where('id', (int) ($evt['line_id'] ?? 0))->first();
        $meta = $line !== null ? Clock::decode($line->meta) : [];
        if ($line === null || $line->fulfill_type !== 'ENTITLE' || empty($meta['cap_until']) || empty($meta['license_id'])) {
            return;
        }
        $l = DB::table('lic_licenses')->where('id', (int) $meta['license_id'])->first();
        if ($l === null || $l->converted_at !== null) {
            return;
        }
        $end = min(array_filter([(string) $l->expires_at, (string) $meta['cap_until']]));
        $at = Clock::parse($end)->subDays((int) config('market.license.copy_convert_before_days', 30));
        $at = $at < Clock::now() ? Clock::now() : $at;
        DB::table('lic_licenses')->where('id', $l->id)->whereNull('converted_at')->update(['copy_convert_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => now()]);
    }

    /** partner.membership.*：exited / cleared 登记义务期末，restored 删除 */
    public function onMembership(string $type, array $p): void
    {
        $sid = (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0);
        $action = substr($type, strrpos($type, '.') + 1);
        if ($sid <= 0) {
            return;
        }
        if ($action === 'restored') {
            DB::table('mkv_seller_exits')->where('subject_id', $sid)->delete();

            return;
        }
        if (! in_array($action, ['exited', 'cleared'], true)) {
            return;
        }
        $end = isset($p['obligation_end_at']) ? Clock::parse((string) $p['obligation_end_at']) : null;
        DB::table('mkv_seller_exits')->updateOrInsert(['subject_id' => $sid], ['action' => $action, 'obligation_end_at' => $end?->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);
    }
}
