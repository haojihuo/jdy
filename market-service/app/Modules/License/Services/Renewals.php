<?php

namespace App\Modules\License\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Trade\Services\Checkout;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 续费、升档 / 加席位、更新服务（自动续费见 AutoRenew）（M1 §3.1 §4.2，MH5）。组好 ENTITLE 行交给 Checkout 走同一套定价 + 确认单令牌。
 *   renew($license, $skuId?, $qty)     任何阶段续费恢复（K15）；可改周期（月↔年 = 换同商品的另一个订阅 SKU）；试用转正也走这里
 *   change($license, $skuId?, $seats?) 升档 / 加席位：补差 = (新日价 − 旧日价) × 剩余天数（向上取整到分），立即生效；降档 / 减席位不在这里（下个周期）
 *   updateService($license, $skuId)    买断的更新支持期续 12 个月（ADDON/update 商品）
 * 已售授权不受订阅开关影响（契约 §0.2）：续费不检查 subscription 开关。
 */
final class Renewals
{
    public function __construct(private readonly Checkout $checkout, private readonly Catalog $catalog) {}

    public function renew(object $l, int $userId, ?int $skuId = null, int $qty = 1): array
    {
        \App\Modules\Refund\Services\RefundPrep::assertNotHolding([(int) $l->id]);
        if (! in_array($l->state, ['ACTIVE', 'GRACE', 'READONLY', 'SUSPENDED', 'TRIAL_FROZEN', 'EXPIRED'], true) || ! in_array($l->type, ['SUBSCRIPTION', 'TRIAL'], true)) {
            throw MarketException::stateConflict((string) $l->state, ['ACTIVE', 'GRACE', 'READONLY', 'SUSPENDED', 'TRIAL_FROZEN'], '只有订阅 / 试用授权能续费');
        }
        $p = $this->catalog->product((int) $l->product_id) ?? throw MarketException::productNotFound();
        $sku = $this->subscriptionSku($p, $skuId ?? ($l->sku_id !== null ? (int) $l->sku_id : null), (int) $l->company_id);
        $line = array_merge($this->checkout->line(1, $p, $sku, max(1, $qty)), ['fulfill_type' => 'ENTITLE', 'version_id' => null, 'meta' => ['action' => 'RENEW', 'license_id' => (int) $l->id]]);
        $line['fulfill_type'] = 'ENTITLE';
        if ($sku['pricing_mode'] === 'PER_SEAT') {
            $line['qty'] = max(1, (int) ($l->seats ?? 1));
        }
        if ($p['status'] === 'LOCKED') { // K7（MS2 LockedRenewal）：售后义务期内可续，最多续到义务期末
            $k7 = class_exists(\App\Modules\Service\Services\LockedRenewal::class) ? app(\App\Modules\Service\Services\LockedRenewal::class)->allow($l, $p, $sku, (int) $line['qty']) : null;
            $k7 ?? throw MarketException::stateConflict('LOCKED', [], '服务商已退出，不能续费；到期前可免费转为永久副本');
            $line['meta']['cap_until'] = $k7['cap_until'];
            isset($k7['fixed_amount_cents']) && $line['fixed_amount_cents'] = $k7['fixed_amount_cents'];
        }

        return $this->quote($l, $userId, [$line], 'RENEW');
    }

    public function change(object $l, int $userId, ?int $skuId, ?int $seats): array
    {
        if (! in_array($l->state, ['ACTIVE', 'GRACE'], true) || $l->type !== 'SUBSCRIPTION' || $l->expires_at === null) {
            throw MarketException::stateConflict((string) $l->state, ['ACTIVE', 'GRACE'], '只有生效中的订阅能升档或加席位');
        }
        $p = $this->catalog->product((int) $l->product_id) ?? throw MarketException::productNotFound();
        $old = $this->catalog->sku((int) $l->sku_id) ?? throw MarketException::productNotFound();
        $new = $skuId ? $this->subscriptionSku($p, $skuId, (int) $l->company_id) : $old;
        $oldQty = $old['pricing_mode'] === 'PER_SEAT' ? max(1, (int) ($l->seats ?? 1)) : 1;
        $newQty = $new['pricing_mode'] === 'PER_SEAT' ? max(1, (int) ($seats ?? $l->seats ?? 1)) : 1;
        if ((int) $new['id'] === (int) $old['id'] && $newQty <= $oldQty) {
            throw MarketException::validation(['seats' => ['升档要选更高的版本档，加席位要比现在多；降档 / 减席位在下个周期生效']]);
        }
        $periodDays = max(1, (int) ($old['period_months'] ?? 12) * 30);
        $oldDaily = (int) $old['list_price_cents'] * $oldQty / $periodDays;
        $newDaily = (int) $new['list_price_cents'] * $newQty / max(1, (int) ($new['period_months'] ?? 12) * 30);
        if ($newDaily <= $oldDaily) {
            throw MarketException::validation(['sku_id' => ['新规格的日价不高于现在，属于降档，下个周期生效']]);
        }
        $remainDays = max(0, (int) ceil((Clock::parse($l->expires_at)->getTimestamp() - Clock::now()->getTimestamp()) / 86400));
        $diff = (int) ceil(($newDaily - $oldDaily) * $remainDays);
        $line = $this->checkout->line(1, $p, $new, 1);
        $line['fulfill_type'] = 'ENTITLE';
        $line['version_id'] = null;
        $line['fixed_amount_cents'] = $diff;
        $line['meta'] = ['action' => 'CHANGE', 'license_id' => (int) $l->id, 'sku_id' => (int) $new['id'], 'seats' => $new['pricing_mode'] === 'PER_SEAT' ? $newQty : ($new['seats'] ?? null), 'remain_days' => $remainDays];

        return $this->quote($l, $userId, [$line], 'ADDON');
    }

    public function updateService(object $l, int $userId, int $skuId): array
    {
        if ($l->type !== 'PERPETUAL' || ! in_array($l->state, ['ACTIVE'], true)) {
            throw MarketException::stateConflict((string) $l->state, ['ACTIVE'], '只有买断授权能续更新服务');
        }
        $sku = $this->checkout->buyableSku((int) $l->company_id, $skuId);
        $p = $this->catalog->product((int) $sku['product_id']) ?? throw MarketException::productNotFound();
        if ($p['product_type'] !== 'ADDON' || ($p['template_subtype'] ?? '') !== 'update' || (int) (($p['depends']['for_product_id'] ?? 0)) !== (int) $l->product_id) {
            throw MarketException::validation(['sku_id' => ['这不是该应用的更新服务']]);
        }
        $line = $this->checkout->line(1, $p, $sku, 1);
        $line['fulfill_type'] = 'ENTITLE';
        $line['meta'] = ['action' => 'UPDATE_SERVICE', 'license_id' => (int) $l->id];

        return $this->quote($l, $userId, [$line], 'ADDON');
    }

    private function quote(object $l, int $userId, array $lines, string $kind): array
    {
        $input = ['kind' => $kind, 'license_id' => (int) $l->id];
        $q = $this->checkout->quoteLines((int) $l->company_id, $userId, $lines, $input);
        $q['replay_lines'] = $lines;
        $q['kind'] = $kind;
        $q['license_id'] = (int) $l->id;

        return $q;
    }

    private function subscriptionSku(array $p, ?int $skuId, int $companyId): array
    {
        $sku = $skuId ? $this->catalog->sku($skuId) : null;
        if ($sku !== null && $sku['pricing_mode'] === 'QUOTE') {
            // 专属报价只对那一次有效：续费回到报价时参照的公开规格
            $base = DB::table('mkq_quotes')->where('private_sku_id', $sku['id'])->value('base_sku_id');
            $sku = $base ? $this->catalog->sku((int) $base) : null;
        }
        if ($sku === null || (int) $sku['product_id'] !== (int) $p['id'] || $sku['status'] !== 'ACTIVE'
            || ($sku['private_company_id'] !== null && (int) $sku['private_company_id'] !== $companyId)) {
            $sku = null;
            foreach ($this->catalog->skus((int) $p['id'], $companyId) as $s) {
                if ($s['private_company_id'] === null && in_array($s['pricing_mode'], ['SUBSCRIPTION', 'PER_SEAT'], true)) {
                    $sku = $s;
                    break;
                }
            }
        }
        if ($sku === null || ! in_array($sku['pricing_mode'], ['SUBSCRIPTION', 'PER_SEAT'], true)) {
            throw MarketException::validation(['sku_id' => ['没有可续费的订阅规格']]);
        }

        return $sku;
    }
}
