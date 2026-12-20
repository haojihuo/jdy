<?php

namespace App\Modules\License\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\Features;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 套餐赠送应用（K8，MH8）与试用（M1 §3.1，C3 C4）。
 *   grantEditionGifts：billing 版本开通时投进来；一期只赠自营（伙伴商品受 edition_gift_partner 开关）；赠品 = 永久副本 GIFT/COPY
 *   deductions：套餐退款时，已安装赠品按目录价扣减
 *   revokeUninstalled：套餐降级 / 到期，未安装的赠品失效
 *   startTrial：订阅开关；每企业每商品一次；试用只能托管（C4）
 */
final class Gifts
{
    public function __construct(private readonly Licenses $licenses, private readonly Catalog $catalog, private readonly Features $features) {}

    public function grantEditionGifts(int $companyId, string $billingOrderNo, array $items, ?string $expiresAt = null): array
    {
        $out = [];
        foreach ($items as $it) {
            $p = $this->catalog->product($it['product_id'] ?? $it['product_code'] ?? 0);
            if ($p === null || $p['product_type'] === 'BUNDLE' || $p['product_type'] === 'SERVICE') {
                $out[] = ['item' => $it, 'status' => 'SKIPPED', 'reason' => 'PRODUCT_NOT_GIFTABLE'];

                continue;
            }
            if ((int) $p['owner_partner_id'] > 0 && ! $this->features->on('edition_gift_partner')) {
                $out[] = ['item' => $it, 'status' => 'SKIPPED', 'reason' => 'FEATURE_DISABLED'];

                continue;
            }
            $sku = isset($it['sku_id']) ? $this->catalog->sku((int) $it['sku_id']) : ($this->catalog->skus((int) $p['id'])[0] ?? null);
            $id = $this->licenses->grant([
                'company_id' => $companyId, 'product_id' => (int) $p['id'], 'sku_id' => $sku['id'] ?? null, 'type' => 'GIFT', 'mode' => 'COPY', 'source' => 'EDITION_GIFT',
                // 订阅类与套餐同到期；买断 / 免费类是永久副本（M1 §2.10，MH.md：由 market 按商品类型决定）
                'source_ref' => 'gift:'.$billingOrderNo.':'.$p['id'], 'source_order_no' => $billingOrderNo,
                'expires_at' => ($sku['license_type'] ?? '') === 'SUBSCRIPTION' ? $expiresAt : null,
                'meta' => ['catalog_price_cents' => (int) ($sku['list_price_cents'] ?? 0)],
            ]);
            $out[] = ['item' => $it, 'status' => 'GRANTED', 'license_id' => $id];
        }

        return ['items' => $out];
    }

    public function deductions(int $companyId, string $billingOrderNo): array
    {
        $items = [];
        $total = 0;
        foreach (DB::table('lic_licenses')->where('company_id', $companyId)->where('source', 'EDITION_GIFT')->where('source_order_no', $billingOrderNo)->get() as $l) {
            $installed = DB::table('lic_installations')->where('license_id', $l->id)->whereIn('state', ['ACTIVE', 'PARTIAL'])->exists();
            $price = (int) (json_decode((string) $l->meta, true)['catalog_price_cents'] ?? 0);
            $items[] = ['license_id' => (int) $l->id, 'product_id' => (int) $l->product_id, 'installed' => $installed, 'catalog_price_cents' => $price];
            $total += $installed ? $price : 0;
        }

        return ['company_id' => $companyId, 'order_no' => $billingOrderNo, 'deduct_cents' => $total, 'items' => $items];
    }

    public function revokeUninstalled(int $companyId, string $billingOrderNo, string $reason): array
    {
        $n = 0;
        foreach (DB::table('lic_licenses')->where('company_id', $companyId)->where('source', 'EDITION_GIFT')->where('source_order_no', $billingOrderNo)->whereIn('state', Licenses::HELD)->get() as $l) {
            if (! DB::table('lic_installations')->where('license_id', $l->id)->whereIn('state', ['ACTIVE', 'PARTIAL', 'INSTALLING'])->exists()) {
                $this->licenses->revoke((int) $l->id, 'REVOKED', $reason);
                $n++;
            }
        }

        return ['revoked' => $n];
    }

    public function startTrial(int $companyId, int $userId, int|string $productCode, ?int $skuId): int
    {
        $this->features->assert('subscription');
        $p = $this->catalog->product($productCode) ?? throw MarketException::productNotFound();
        if ($p['status'] !== 'ON_SALE') {
            throw MarketException::productNotFound();
        }
        $sku = null;
        foreach ($this->catalog->skus((int) $p['id'], $companyId) as $s) {
            if ((int) ($s['trial_days'] ?? 0) > 0 && ($skuId === null || (int) $s['id'] === $skuId)) {
                $sku = $s;
                break;
            }
        }
        if ($sku === null) {
            throw MarketException::validation(['sku_id' => ['这个商品不提供试用']]);
        }
        if ($sku['install_mode'] !== 'MANAGED') {
            throw MarketException::validation(['sku_id' => ['试用只能用托管模式（C4）']]);
        }
        if (DB::table('lic_licenses')->where('company_id', $companyId)->where('product_id', $p['id'])->exists()) {
            throw MarketException::duplicate('已试用过或已拥有这个应用');
        }

        return $this->licenses->grant([
            'company_id' => $companyId, 'product_id' => (int) $p['id'], 'sku_id' => (int) $sku['id'], 'type' => 'TRIAL', 'mode' => 'MANAGED', 'source' => 'TRIAL',
            'source_ref' => 'trial:'.$companyId.':'.$p['id'], 'expires_at' => \App\Support\Clock::now()->addDays((int) $sku['trial_days'])->format('Y-m-d H:i:s'),
            'seats' => $sku['seats'] !== null ? (int) $sku['seats'] : null, 'meta' => ['trial_by' => $userId],
        ]);
    }
}
