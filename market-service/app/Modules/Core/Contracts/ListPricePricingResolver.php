<?php

namespace App\Modules\Core\Contracts;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Support\Types;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Support\BundleAllocator;
use App\Modules\Promo\Services\PromoEngine;
use App\Support\MarketException;

/**
 * 默认定价（契约 §4.2）：标价 + 限时折扣 / 组合活动价 + 14 §0 三条组合硬线 + 凑单抵扣（M1 §2.9）。
 * MB 交付定价引擎后 bind 覆盖；MB 的实现也要调 PromoEngine::flashPrice（组合硬线第 5 条：子项在打折时按折扣价算合计）。
 *
 * 佣金（K9 的默认档，MB 规则引擎会按等级 / LC 层覆盖）：系统、模板 30%，AI 小工具 30%，服务 15%；平台自营不算伙伴到手。
 */
final class ListPricePricingResolver implements PricingResolver
{
    public const DEFAULT_COMMISSION_BP = ['APP_SYSTEM' => 3000, 'TEMPLATE' => 3000, 'AI_TOOL' => 3000, 'SERVICE' => 1500, 'ADDON' => 3000, 'BUNDLE' => 3000];

    public function __construct(private readonly Catalog $catalog, private readonly PromoEngine $promo, private readonly Features $features) {}

    public function quote(array $lines, array $buyerCtx): array
    {
        $out = [];
        $groups = [];
        foreach ($lines as $l) {
            if (! empty($l['bundle_group'])) {
                $groups[$l['bundle_group']][] = $l;
            } else {
                $out[] = $this->single($l);
            }
        }
        foreach ($groups as $g) {
            foreach ($this->bundle($g) as $row) {
                $out[] = $row;
            }
        }
        usort($out, fn ($a, $b) => $a['line_no'] <=> $b['line_no']);
        foreach ($out as &$row) {
            if (! empty($row['owned_license_id'])) {
                $row['owned_deduct_cents'] = $row['alloc_cents'];
                $row['platform_borne_cents'] = 0;
                $row['subsidy_cents'] = 0;
            }
            $row['coupon_cents'] = 0;
            $row['pay_cents'] = max(0, $row['alloc_cents'] - $row['owned_deduct_cents']);
            $row['partner_net_cents'] = $row['owner_partner_id'] > 0 ? intdiv(($row['pay_cents'] + $row['platform_borne_cents']) * (10000 - $row['commission_bp']), 10000) : 0;
        }
        unset($row);

        return ['lines' => $out, 'totals' => self::totals($out), 'warnings' => []];
    }

    public static function totals(array $lines): array
    {
        $t = ['list_cents' => 0, 'discount_cents' => 0, 'owned_deduct_cents' => 0, 'coupon_cents' => 0, 'subsidy_cents' => 0, 'pay_cents' => 0];
        foreach ($lines as $l) {
            $t['list_cents'] += (int) $l['list_price_cents'] * (int) $l['qty'];
            $t['discount_cents'] += (int) $l['discount_cents'];
            $t['owned_deduct_cents'] += (int) $l['owned_deduct_cents'];
            $t['coupon_cents'] += (int) ($l['coupon_cents'] ?? 0);
            $t['subsidy_cents'] += (int) $l['subsidy_cents'];
            $t['pay_cents'] += (int) $l['pay_cents'];
        }

        return $t;
    }

    public function validate(array $input): array
    {
        try {
            if (($input['kind'] ?? 'bundle') === 'sku') {
                $err = Types::modeError((string) $input['product_type'], (string) $input['pricing_mode'], (string) $input['install_mode']);
                if ($err !== null) {
                    return ['ok' => false, 'errors' => [['code' => 'PRICING_MODE_NOT_ALLOWED', 'field' => 'install_mode', 'allowed' => null, 'message' => $err, 'trace' => []]]];
                }
                if (($input['pricing_mode'] ?? '') === 'FREE' && (int) ($input['list_price_cents'] ?? 0) !== 0) {
                    return ['ok' => false, 'errors' => [['code' => 'PRICE_OUT_OF_RANGE', 'field' => 'list_price_cents', 'allowed' => ['eq' => 0], 'message' => '免费商品价格必须为 0', 'trace' => []]]];
                }

                return ['ok' => true, 'errors' => []];
            }
            $items = [];
            foreach ((array) ($input['items'] ?? []) as $it) {
                $sku = $this->catalog->sku((int) $it['sku_id']) ?? throw MarketException::validation(['items' => ['子项 SKU 不存在']]);
                $flash = $this->promo->flashPrice((int) $sku['id']);
                $items[] = ['base_cents' => ($flash['price_cents'] ?? (int) $sku['list_price_cents']) * max(1, (int) ($it['qty'] ?? 1)),
                    'mode' => $it['alloc_mode'] ?? 'BY_LIST_PRICE', 'fixed_cents' => $it['alloc_fixed_cents'] ?? null, 'floor_cents' => $it['alloc_floor_cents'] ?? null];
            }
            $kind = (string) ($input['bundle_kind'] ?? 'SAME_OWNER');
            $r = BundleAllocator::allocate((int) $input['bundle_price_cents'], $items, $this->maxPct(), $kind === 'CURATED' && $this->features->on('curated_subsidy'), $kind !== 'ADD_ON');

            return ['ok' => true, 'errors' => [], 'alloc' => $r['alloc'], 'subsidy' => $r['subsidy'], 'sum_base' => $r['sum_base'], 'discount_pct' => $r['discount_pct']];
        } catch (MarketException $e) {
            return ['ok' => false, 'errors' => [['code' => $e->errorCode, 'field' => $e->data['field'] ?? null, 'allowed' => $e->data['allowed'] ?? null, 'message' => $e->getMessage(), 'trace' => $e->data['trace'] ?? []]]];
        }
    }

    public function resolve(array $ctx): array
    {
        $type = (string) ($ctx['product_type'] ?? 'APP_SYSTEM');

        return ['policy' => [
            'bundle_discount_max_pct' => $this->maxPct(),
            'after_sale_days' => (int) config('market.trade.default_after_sale_days', 7),
            'commission_bp' => self::DEFAULT_COMMISSION_BP[$type] ?? 3000,
            'original_price_basis' => 'MIN_30D_DEAL',
        ], 'trace' => [['layer' => 'DEFAULT', 'source' => 'ListPricePricingResolver']]];
    }

    private function maxPct(): int
    {
        return (int) config('market.bundle.discount_max_pct', 40);
    }

    private function base(array $l, array $sku, array $product): array
    {
        return [
            'line_no' => (int) $l['line_no'], 'product_id' => (int) $product['id'], 'sku_id' => (int) $sku['id'], 'qty' => max(1, (int) ($l['qty'] ?? 1)),
            'bundle_group' => $l['bundle_group'] ?? null, 'bundle_product_id' => $l['bundle']['product_id'] ?? null,
            'owner_partner_id' => (int) $product['owner_partner_id'], 'listing_role_id' => $product['listing_role_id'] ?? null,
            'product_type' => (string) $product['product_type'], 'tax_code' => $this->catalog->taxCode($product),
            'commission_bp' => (int) $product['owner_partner_id'] > 0 ? (self::DEFAULT_COMMISSION_BP[$product['product_type']] ?? 3000) : 10000,
            'pricing_snapshot_id' => null, 'campaign_id' => null, 'discount_bearer' => 'PARTNER',
            'owned_license_id' => $l['owned_license_id'] ?? null, 'owned_deduct_cents' => 0, 'subsidy_cents' => 0, 'platform_borne_cents' => 0,
        ] + $l;
    }

    private function single(array $l): array
    {
        $sku = $this->catalog->sku((int) $l['sku_id']) ?? throw MarketException::productNotFound();
        $product = $this->catalog->product((int) $sku['product_id']) ?? throw MarketException::productNotFound();
        $row = $this->base($l, $sku, $product);
        $list = (int) $sku['list_price_cents'];
        $flash = $this->promo->flashPrice((int) $sku['id']);
        $unit = $flash !== null && $flash['price_cents'] < $list ? $flash['price_cents'] : $list;
        $row['list_price_cents'] = $list;
        $row['promo_price_cents'] = $unit;
        $row['alloc_cents'] = $unit * $row['qty'];
        $row['discount_cents'] = ($list - $unit) * $row['qty'];
        if ($unit < $list) {
            $row['campaign_id'] = $flash['campaign_id'];
            $row['discount_bearer'] = $flash['bearer'];
            $row['platform_borne_cents'] = $flash['bearer'] === 'PLATFORM' ? $row['discount_cents'] : 0;
        }

        return $row;
    }

    /** @return list<array> */
    private function bundle(array $children): array
    {
        $meta = (array) ($children[0]['bundle'] ?? []);
        $bundleSku = $this->catalog->sku((int) ($meta['sku_id'] ?? 0)) ?? throw MarketException::productNotFound();
        $bundleProduct = $this->catalog->product((int) $bundleSku['product_id']) ?? throw MarketException::productNotFound();
        $kind = (string) ($bundleProduct['bundle_kind'] ?? 'SAME_OWNER');
        $rows = [];
        $items = [];
        foreach ($children as $c) {
            $sku = $this->catalog->sku((int) $c['sku_id']) ?? throw MarketException::productNotFound();
            $product = $this->catalog->product((int) $sku['product_id']) ?? throw MarketException::productNotFound();
            $row = $this->base($c, $sku, $product);
            $list = (int) $sku['list_price_cents'];
            $flash = $this->promo->flashPrice((int) $sku['id']);
            $unit = $flash !== null && $flash['price_cents'] < $list ? $flash['price_cents'] : $list;
            $item = (array) ($c['item'] ?? []);
            if ($kind === 'ADD_ON' && empty($item['required']) && isset($item['addon_price_cents'])) {
                $unit = min($unit, (int) $item['addon_price_cents']); // 搭配价
            }
            $row['list_price_cents'] = $list;
            $row['promo_price_cents'] = $unit;
            $rows[] = $row;
            $items[] = ['base_cents' => $unit * $row['qty'], 'mode' => $item['alloc_mode'] ?? 'BY_LIST_PRICE', 'fixed_cents' => $item['alloc_fixed_cents'] ?? null, 'floor_cents' => $item['alloc_floor_cents'] ?? null];
        }
        if ($kind === 'ADD_ON') {
            // 搭配购：主商品原价 + 搭配项搭配价，不做组合折扣硬线
            foreach ($rows as $i => &$r) {
                $r['alloc_cents'] = $items[$i]['base_cents'];
                $r['discount_cents'] = $r['list_price_cents'] * $r['qty'] - $r['alloc_cents'];
            }
            unset($r);

            return $rows;
        }
        $price = (int) $bundleSku['list_price_cents'];
        $flashB = $this->promo->flashPrice((int) $bundleSku['id']);
        $platformBorneBundle = 0;
        $bearer = 'PARTNER';
        if ($flashB !== null && $flashB['price_cents'] < $price) {
            $bearer = $flashB['bearer'];
            $platformBorneBundle = $bearer === 'PLATFORM' ? $price - $flashB['price_cents'] : 0;
            // 硬线按组合标价校验（活动价是营销让利，不改变组合本身的定价合规性）
        }
        $alloc = BundleAllocator::allocate($price, $items, $this->maxPct(), $kind === 'CURATED' && $this->features->on('curated_subsidy'));
        $effective = $flashB !== null && $flashB['price_cents'] < $price ? $flashB['price_cents'] : $price;
        // 活动价按分摊比例摊到各子项，尾差归最后一个
        $left = $price - $effective;
        $last = count($rows) - 1;
        foreach ($rows as $i => &$r) {
            $cut = $i === $last ? $left : ($price > 0 ? intdiv(($price - $effective) * $alloc['alloc'][$i], $price) : 0);
            $left -= $cut;
            $r['alloc_cents'] = $alloc['alloc'][$i] - $cut;
            $r['subsidy_cents'] = $alloc['subsidy'][$i];
            $r['discount_cents'] = $r['list_price_cents'] * $r['qty'] - $r['alloc_cents'];
            $r['discount_bearer'] = $bearer;
            $r['campaign_id'] = $flashB['campaign_id'] ?? null;
            $r['platform_borne_cents'] = ($platformBorneBundle > 0 ? $cut : 0) + $r['subsidy_cents'];
            $r['alloc_cents'] = max(0, $r['alloc_cents'] - $r['subsidy_cents']);
        }
        unset($r);

        return $rows;
    }
}
