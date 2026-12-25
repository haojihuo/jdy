<?php

namespace App\Modules\Catalog\Services;

use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 商品读取（契约 §4.2，类名与签名固定）。返回解码好 JSON 字段的数组；不存在返回 null / []。
 * 写商品状态只能经 ProductStateMachine；建专属 SKU（询价，MS2）经 createPrivateSku。
 */
final class Catalog
{
    private const JSON_PRODUCT = ['media', 'depends', 'meta'];

    private const JSON_SKU = ['spec', 'version_policy', 'milestones', 'regions'];

    public function product(int|string $idOrCode): ?array
    {
        $q = DB::table('mkt_products');
        $row = is_int($idOrCode) || ctype_digit((string) $idOrCode) ? $q->where('id', (int) $idOrCode)->first() : $q->where('code', (string) $idOrCode)->first();

        return $row === null ? null : self::decode((array) $row, self::JSON_PRODUCT);
    }

    public function version(int $id): ?array
    {
        $row = DB::table('mkt_product_versions')->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        $v = (array) $row;
        $v['manifest'] = Clock::decode($v['manifest_json'] ?? null);
        $v['inventory'] = Clock::decode($v['inventory_json'] ?? null);
        unset($v['manifest_json'], $v['inventory_json']);

        return $v;
    }

    public function sku(int $id): ?array
    {
        $row = DB::table('mkt_skus')->where('id', $id)->first();

        return $row === null ? null : self::decode((array) $row, self::JSON_SKU);
    }

    /** @return list<array<string, mixed>> 本商品可售 SKU（对某企业：含它的专属 SKU） */
    public function skus(int $productId, ?int $companyId = null, bool $activeOnly = true): array
    {
        $q = DB::table('mkt_skus')->where('product_id', $productId)->orderBy('id');
        if ($activeOnly) {
            $q->where('status', 'ACTIVE')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', Clock::ts()));
        }
        $q->where(fn ($w) => $companyId === null ? $w->whereNull('private_company_id') : $w->whereNull('private_company_id')->orWhere('private_company_id', $companyId));

        return $q->get()->map(fn ($r) => self::decode((array) $r, self::JSON_SKU))->all();
    }

    /**
     * 对外起价的唯一口径（市场列表、官网素材、分销选品共用）：只算「谁都能直接买」的规格，和详情页、下单（Checkout::buyableSku）一致。
     *   - 停用、过期、某家企业的专属报价：不算
     *   - 询价规格：标价不是成交价（常常是 0），不参与比价；只剩询价时 price_cents = null、modes = ['QUOTE']
     *   - 一个能买的都没有：price_cents = null、modes = []。null 是「没有标价」，不是免费
     * modes 按价格从低到高、询价排最后，第一个就是起价那个规格的计价方式。
     *
     * @param  list<int>  $productIds
     * @return array<int, array{price_cents: ?int, modes: list<string>}>
     */
    public static function publicPrices(array $productIds): array
    {
        $out = array_fill_keys(array_map('intval', $productIds), ['price_cents' => null, 'modes' => []]);
        if ($out === []) {
            return [];
        }
        $rows = DB::table('mkt_skus')->whereIn('product_id', array_keys($out))->where('status', 'ACTIVE')->whereNull('private_company_id')
            ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', Clock::ts()))
            ->orderBy('list_price_cents')->orderBy('id')->get(['product_id', 'list_price_cents', 'pricing_mode']);
        $quote = [];
        foreach ($rows as $s) {
            $pid = (int) $s->product_id;
            if ($s->pricing_mode === 'QUOTE') {
                $quote[$pid] = true;

                continue;
            }
            $out[$pid]['price_cents'] ??= (int) $s->list_price_cents;
            in_array($s->pricing_mode, $out[$pid]['modes'], true) || $out[$pid]['modes'][] = (string) $s->pricing_mode;
        }
        foreach (array_keys($quote) as $pid) {
            $out[$pid]['modes'][] = 'QUOTE';
        }

        return $out;
    }

    /** @return list<array<string, mixed>> 组合子项（按 sort） */
    public function bundleItems(int $bundleProductId): array
    {
        return DB::table('mkt_bundle_items')->where('bundle_product_id', $bundleProductId)->orderBy('sort')->orderBy('id')->get()
            ->map(function ($r) {
                $a = (array) $r;
                $a['install_after'] = Clock::decode($a['install_after'] ?? null);
                $a['target_json'] = Clock::decode($a['target_json'] ?? null);

                return $a;
            })->all();
    }

    /** 当前在售版本；组合子项 PINNED 时给锁定版本 */
    public function currentVersion(int $productId): ?array
    {
        $vid = DB::table('mkt_products')->where('id', $productId)->value('current_version_id');

        return $vid ? $this->version((int) $vid) : null;
    }

    /** 询价报价用（MS2 Quote）：建一次性专属 SKU，只对该企业可见、到期失效 */
    public function createPrivateSku(int $productId, int $companyId, array $spec, int $priceCents, string $sourceRef, string $expiresAt): int
    {
        $p = $this->product($productId) ?? throw MarketException::productNotFound();
        $base = DB::table('mkt_skus')->where('product_id', $productId)->whereNull('private_company_id')->orderBy('id')->first();
        $existing = DB::table('mkt_skus')->where('source_ref', mb_substr($sourceRef, 0, 128))->value('id');
        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('mkt_skus')->insertGetId([
            'product_id' => $productId, 'sku_code' => 'Q'.$productId.'-'.$companyId.'-'.substr(sha1($sourceRef), 0, 10), 'name' => (string) ($spec['name'] ?? '专属报价'),
            'spec' => json_encode($spec, JSON_UNESCAPED_UNICODE), 'pricing_mode' => 'QUOTE', 'license_type' => $base->license_type ?? 'PERPETUAL',
            'install_mode' => $base->install_mode ?? $p['install_mode'], 'period_months' => $spec['period_months'] ?? ($base->period_months ?? null),
            'seats' => $spec['seats'] ?? ($base->seats ?? null), 'max_instances' => 1, 'list_price_cents' => max(0, $priceCents),
            'min_qty' => 1, 'max_qty' => 1, // 报价是整单总价，spec.qty 只作说明
            'milestones' => isset($spec['milestones']) ? json_encode($spec['milestones'], JSON_UNESCAPED_UNICODE) : ($base->milestones ?? null),
            'status' => 'ACTIVE', 'private_company_id' => $companyId, 'source_ref' => mb_substr($sourceRef, 0, 128), 'expires_at' => $expiresAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 税目：后台类目上的税目，没有按类型默认 */
    public function taxCode(array $product): string
    {
        if (! empty($product['back_category_id'])) {
            $c = DB::table('mkt_categories')->where('id', $product['back_category_id'])->value('tax_code');
            if ($c) {
                return (string) $c;
            }
        }

        return \App\Modules\Catalog\Support\Types::defaultTaxCode((string) $product['product_type']);
    }

    /** K10：划线价 = 近 30 天最低成交价（没有成交 = 不显示划线价） */
    public function originalPrice(int $skuId): ?int
    {
        $v = DB::table('mkt_deal_prices')->where('sku_id', $skuId)->where('dealt_at', '>=', Clock::now()->subDays(30)->format('Y-m-d H:i:s'))->min('price_cents');

        return $v === null ? null : (int) $v;
    }

    public static function decode(array $row, array $fields): array
    {
        foreach ($fields as $f) {
            if (array_key_exists($f, $row)) {
                $row[$f] = Clock::decode($row[$f]);
            }
        }

        return $row;
    }

    /** 买家可见的商品形状（不含主人内部字段） */
    public function publicShape(array $p): array
    {
        return array_intersect_key($p, array_flip(['id', 'code', 'product_type', 'template_subtype', 'bundle_kind', 'service_kind', 'title', 'subtitle', 'icon', 'media', 'description',
            'owner_partner_id', 'status', 'price_status', 'install_mode', 'ai_generated', 'after_sale_days', 'usage_cost_mode', 'depends', 'sales_count', 'current_version_id']));
    }
}
