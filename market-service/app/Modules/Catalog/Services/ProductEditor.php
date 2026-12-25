<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Support\Types;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Support\BundleAllocator;
use App\Support\Clock;
use App\Support\MarketException;
use App\Support\RichHtmlSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 商品资料编辑（平台自营 + 给 MB 伙伴端复用）。状态只经 ProductStateMachine 改；这里只改资料、SKU、组合项、版本记录。
 *   - C4：SKU 的定价模式与安装模式必须匹配（Types::modeError）
 *   - 组合：保存组合项或组合价时按 BundleAllocator 三条硬线校验（契约 §7.4）
 *   - 价格只由服务端存；划线价（original_price_cents）不收前端值（K10）
 *   - 资料、规格存好后发 catalog.product.updated：市场列表的价格和文字马上跟着变，不等每晚校对
 */
final class ProductEditor
{
    private const PRODUCT_FIELDS = ['title', 'subtitle', 'icon', 'media', 'description', 'template_subtype', 'bundle_kind', 'service_kind', 'back_category_id', 'install_mode',
        'ai_generated', 'after_sale_days', 'usage_cost_mode', 'depends', 'allow_curated', 'curated_floor_cents', 'allow_joint', 'on_sale_from', 'on_sale_to', 'meta', 'source_type', 'source_ref'];

    private const SKU_FIELDS = ['name', 'spec', 'pricing_mode', 'install_mode', 'period_months', 'seats', 'max_instances', 'version_policy', 'update_months', 'trial_days',
        'list_price_cents', 'min_qty', 'max_qty', 'edition', 'milestones', 'regions', 'status'];

    public function __construct(private readonly Catalog $catalog, private readonly Features $features) {}

    public function createProduct(array $in, int $ownerPartnerId, int $ownerCompanyId, int $operatorId): int
    {
        if (! in_array($in['product_type'] ?? '', Types::PRODUCT_TYPES, true)) {
            throw MarketException::validation(['product_type' => ['商品类型不对']]);
        }
        $code = (string) ($in['code'] ?? '');
        if ($code === '') {
            $code = 'com.'.($ownerPartnerId > 0 ? 'p'.$ownerPartnerId : 'platform').'.'.strtolower(bin2hex(random_bytes(5)));
        }
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{2,127}$/', $code)) {
            throw MarketException::validation(['code' => ['商品编码只能用小写字母、数字、点、横线、下划线']]);
        }
        if (DB::table('mkt_products')->where('code', $code)->exists()) {
            throw MarketException::duplicate('商品编码已存在');
        }
        $row = $this->productRow($in) + ['code' => $code, 'product_type' => $in['product_type'], 'owner_partner_id' => $ownerPartnerId, 'owner_company_id' => $ownerCompanyId,
            'seller_partner_id' => (int) config('market.platform_seller_id', 1), 'listing_role_id' => $in['listing_role_id'] ?? null, 'status' => 'DRAFT',
            'install_mode' => $in['install_mode'] ?? ($in['product_type'] === 'TEMPLATE' ? 'COPY' : 'COPY'), 'created_by' => $operatorId, 'created_at' => now(), 'updated_at' => now()];
        $id = (int) DB::table('mkt_products')->insertGetId($row);
        $this->syncLinks($id, $in);

        return $id;
    }

    public function updateProduct(int $id, array $in): void
    {
        $p = DB::table('mkt_products')->where('id', $id)->first() ?? throw MarketException::productNotFound();
        if (in_array($p->status, ['ARCHIVED', 'LOCKED'], true)) {
            throw MarketException::stateConflict((string) $p->status, [], '商品已归档 / 锁定，不能编辑');
        }
        $row = $this->productRow($in);
        if ($row !== []) {
            DB::table('mkt_products')->where('id', $id)->update($row + ['cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
        }
        $this->syncLinks($id, $in);
        $this->changed($id);
    }

    public function saveSku(int $productId, array $in, ?int $skuId = null): int
    {
        $p = $this->catalog->product($productId) ?? throw MarketException::productNotFound();
        $row = array_intersect_key($in, array_flip(self::SKU_FIELDS));
        if (! empty($row['milestones']) && abs(array_sum(array_map(static fn ($m) => (float) (is_array($m) ? ($m['pct'] ?? 0) : 0), (array) $row['milestones'])) - 100) > 0.01) {
            throw MarketException::validation(['milestones' => ['各里程碑的比例合计要等于 100%']]); // 不等于 100 时履约会退回成一个「交付验收」，和页面写的不一样
        }
        foreach (['spec', 'version_policy', 'milestones', 'regions'] as $j) {
            if (array_key_exists($j, $row)) {
                $row[$j] = Clock::json($row[$j]);
            }
        }
        $old = $skuId ? (DB::table('mkt_skus')->where('id', $skuId)->where('product_id', $productId)->first() ?? throw MarketException::notFound('SKU 不存在')) : null;
        $mode = (string) ($row['pricing_mode'] ?? $old->pricing_mode ?? '');
        if (! in_array($mode, Types::PRICING_MODES, true)) {
            throw MarketException::validation(['pricing_mode' => ['定价模式不对']]);
        }
        $install = (string) ($row['install_mode'] ?? $old->install_mode ?? (in_array($mode, ['SUBSCRIPTION', 'PER_SEAT'], true) ? 'MANAGED' : 'COPY'));
        if ($err = Types::modeError($p['product_type'], $mode, $install, $p['template_subtype'] ?? null)) { // Q1：带上子类型（官网素材可订阅）
            throw MarketException::validation(['install_mode' => [$err]]);
        }
        if ((int) ($row['trial_days'] ?? $old->trial_days ?? 0) > 0 && $install !== 'MANAGED') {
            throw MarketException::validation(['trial_days' => ['试用只能用托管模式（C4）']]);
        }
        if ($mode === 'FREE') {
            $row['list_price_cents'] = 0;
        }
        if ((int) ($row['max_instances'] ?? 1) !== 1) {
            $row['max_instances'] = 1; // K6
        }
        $row['install_mode'] = $install;
        $row['pricing_mode'] = $mode;
        $row['license_type'] = Types::licenseType($mode);
        if ($p['product_type'] === 'BUNDLE' && isset($row['list_price_cents'])) {
            $this->checkBundle($productId, (int) $row['list_price_cents']);
        }
        if ($old) {
            DB::table('mkt_skus')->where('id', $old->id)->update($row + ['updated_at' => now()]);
            $this->changed($productId);

            return (int) $old->id;
        }

        $new = (int) DB::table('mkt_skus')->insertGetId($row + ['product_id' => $productId, 'sku_code' => $in['sku_code'] ?? $p['code'].'.'.strtolower(bin2hex(random_bytes(3))),
            'created_at' => now(), 'updated_at' => now()]);
        $this->changed($productId);

        return $new;
    }

    /** 组合项整体覆盖：[{child_product_id, child_sku_id, qty?, required?, is_core?, sort?, alloc_mode?, alloc_fixed_cents?, alloc_floor_cents?, install_after?, version_policy?}] */
    public function saveBundleItems(int $bundleId, array $items): array
    {
        $p = $this->catalog->product($bundleId) ?? throw MarketException::productNotFound();
        if ($p['product_type'] !== 'BUNDLE') {
            throw MarketException::validation(['product_id' => ['不是组合商品']]);
        }
        if (count($items) < 2) {
            throw MarketException::validation(['items' => ['组合至少两个子商品']]);
        }
        DB::transaction(function () use ($bundleId, $items, $p) {
            DB::table('mkt_bundle_items')->where('bundle_product_id', $bundleId)->delete();
            foreach (array_values($items) as $i => $it) {
                $child = $this->catalog->product((int) $it['child_product_id']) ?? throw MarketException::validation(['items' => ['子商品不存在']]);
                $sku = $this->catalog->sku((int) $it['child_sku_id']);
                if ($sku === null || (int) $sku['product_id'] !== (int) $child['id']) {
                    throw MarketException::validation(['items' => ['子商品 SKU 不对']]);
                }
                if ($child['product_type'] === 'BUNDLE') {
                    throw MarketException::validation(['items' => ['组合不能嵌套组合']]);
                }
                if ($p['bundle_kind'] === 'SAME_OWNER' && (int) $child['owner_partner_id'] !== (int) $p['owner_partner_id']) {
                    throw MarketException::validation(['items' => ['同伙伴组合只能放自己的商品']]);
                }
                if ($p['bundle_kind'] === 'CURATED' && (int) $child['owner_partner_id'] > 0 && ! $child['allow_curated']) {
                    throw MarketException::validation(['items' => ['「'.$child['title'].'」的主人没有开「允许参加平台组合」']]);
                }
                DB::table('mkt_bundle_items')->insert([
                    'bundle_product_id' => $bundleId, 'child_product_id' => (int) $child['id'], 'child_sku_id' => (int) $sku['id'], 'qty' => max(1, (int) ($it['qty'] ?? 1)),
                    'required' => (bool) ($it['required'] ?? true), 'is_core' => (bool) ($it['is_core'] ?? false), 'sort' => (int) ($it['sort'] ?? $i),
                    'version_policy' => in_array($it['version_policy'] ?? '', ['FOLLOW_LATEST', 'PINNED'], true) ? $it['version_policy'] : 'FOLLOW_LATEST',
                    'pinned_version_id' => $it['pinned_version_id'] ?? null, 'install_after' => Clock::json($it['install_after'] ?? null),
                    'alloc_mode' => ($it['alloc_mode'] ?? '') === 'FIXED' ? 'FIXED' : 'BY_LIST_PRICE', 'alloc_fixed_cents' => $it['alloc_fixed_cents'] ?? null,
                    'alloc_floor_cents' => $it['alloc_floor_cents'] ?? ($child['curated_floor_cents'] ?? null), 'addon_price_cents' => $it['addon_price_cents'] ?? null,
                    'partner_confirm_status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $sku = $this->catalog->skus($bundleId, null, false)[0] ?? null;
            if ($sku !== null) {
                $this->checkBundle($bundleId, (int) $sku['list_price_cents']);
            }
        });

        return $this->catalog->bundleItems($bundleId);
    }

    /** 组合价硬线（违反抛定价码） */
    public function checkBundle(int $bundleId, int $price): array
    {
        $p = $this->catalog->product($bundleId);
        $items = [];
        foreach ($this->catalog->bundleItems($bundleId) as $it) {
            $s = $this->catalog->sku((int) $it['child_sku_id']);
            $items[] = ['base_cents' => (int) ($s['list_price_cents'] ?? 0) * max(1, (int) $it['qty']), 'mode' => $it['alloc_mode'], 'fixed_cents' => $it['alloc_fixed_cents'], 'floor_cents' => $it['alloc_floor_cents']];
        }
        if ($items === []) {
            return [];
        }

        return BundleAllocator::allocate($price, $items, (int) config('market.bundle.discount_max_pct', 40),
            ($p['bundle_kind'] ?? '') === 'CURATED' && $this->features->on('curated_subsidy'));
    }

    /** 版本记录（包由 MB 打包 / installer 产出；这里只登记与改审核状态） */
    public function createVersion(int $productId, array $in): int
    {
        $this->catalog->product($productId) ?? throw MarketException::productNotFound();
        if (DB::table('mkt_product_versions')->where('product_id', $productId)->where('version', $in['version'])->where('edition', $in['edition'] ?? null)->exists()) {
            throw MarketException::duplicate('版本号已存在');
        }

        return (int) DB::table('mkt_product_versions')->insertGetId([
            'product_id' => $productId, 'version' => (string) $in['version'], 'version_no' => (int) DB::table('mkt_product_versions')->where('product_id', $productId)->max('version_no') + 1,
            'edition' => $in['edition'] ?? null, 'package_sha256' => $in['package_sha256'] ?? null, 'package_kind' => $in['package_kind'] ?? null,
            'manifest_json' => Clock::json($in['manifest'] ?? null), 'inventory_json' => Clock::json($in['inventory'] ?? null), 'review_status' => 'DRAFT',
            'build_id' => $in['build_id'] ?? null, 'channel' => $in['channel'] ?? 'stable', 'is_major' => (bool) ($in['is_major'] ?? false), 'changelog' => $in['changelog'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * 提交以后才通知（外层还有事务就等最外层提交，回滚了就不发）。
     * 通知出任何错只记日志：资料已经存好，不能让页面以为没存上。监听器失败的事件由 market:outbox 每分钟重试，每晚还有全量校对。
     */
    private function changed(int $productId): void
    {
        DB::afterCommit(static function () use ($productId): void {
            try {
                MarketEvents::emit('catalog.product.updated', ['product_id' => $productId], 'cpu:'.$productId.':'.bin2hex(random_bytes(8)));
            } catch (Throwable $e) {
                Log::warning('catalog.product_updated_notify_failed', ['product_id' => $productId, 'error' => $e->getMessage()]);
            }
        });
    }

    private function productRow(array $in): array
    {
        $row = array_intersect_key($in, array_flip(self::PRODUCT_FIELDS));
        foreach (['media', 'depends', 'meta'] as $j) {
            if (array_key_exists($j, $row)) {
                $row[$j] = Clock::json($row[$j]);
            }
        }
        if (is_string($row['description'] ?? null)) {
            $row['description'] = RichHtmlSanitizer::clean($row['description']); // 介绍是富文本，存之前过白名单（没问题的内容一字不变）
        }
        if (isset($row['bundle_kind']) && ! in_array($row['bundle_kind'], Types::BUNDLE_KINDS, true)) {
            throw MarketException::validation(['bundle_kind' => ['组合形态不对']]);
        }

        return $row;
    }

    private function syncLinks(int $id, array $in): void
    {
        if (isset($in['category_ids'])) {
            DB::table('mkt_product_categories')->where('product_id', $id)->delete();
            foreach (array_unique(array_map('intval', (array) $in['category_ids'])) as $c) {
                DB::table('mkt_product_categories')->insert(['product_id' => $id, 'category_id' => $c]);
            }
        }
        if (isset($in['tag_ids'])) {
            DB::table('mkt_product_tags')->where('product_id', $id)->delete();
            foreach (array_unique(array_map('intval', (array) $in['tag_ids'])) as $t) {
                DB::table('mkt_product_tags')->insert(['product_id' => $id, 'tag_id' => $t]);
            }
        }
    }
}
