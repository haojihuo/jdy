<?php

namespace App\Modules\Seed\Services;

use App\Modules\Catalog\Services\ProductEditor;
use App\Modules\Listing\Services\Listings;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 首批平台自营商品（契约 MZ16，MD 包）。数据在 Data/first-batch.json（随 market-service 部署，seeder 每次部署都跑）；
 * 每个系统商品的「源系统蓝图」在仓库 server/seed/market/systems/*.json（/tmp 回环用，也是平台企业里搭源系统的说明书）。
 *
 * 为什么这样分：
 *   - 种子只建 DRAFT 商品 + SKU + 组合项，不建版本、不打包、不上架——包要从平台企业里真实的系统导出（installer package_export 带机审），
 *     上架要过审核与双人；这些都由总控部署后按 server/seed/market/README.md 执行。
 *   - 幂等：按 code 判断，商品已存在就不改它的任何字段（平台可能已经改过标题、价格、类目）；只补缺的 SKU / 类目 / 标签 / 组合项。
 */
final class FirstBatch
{
    public function __construct(private readonly ProductEditor $editor) {}

    /** @return array{batch: string, note: string, products: list<array<string, mixed>>} */
    public static function data(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Data/first-batch.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    /** @param list<string>|null $only 商品编码过滤 @return list<array<string, mixed>> */
    public static function products(?array $only = null): array
    {
        $all = self::data()['products'];
        if ($only === null || $only === []) {
            return $all;
        }
        $unknown = array_diff($only, array_column($all, 'code'));
        if ($unknown !== []) {
            throw new \InvalidArgumentException('不认识的商品编码：'.implode(',', $unknown));
        }

        return array_values(array_filter($all, static fn (array $p) => in_array($p['code'], $only, true)));
    }

    public static function platformCompanyId(): int
    {
        return (int) (((array) config('market.platform_company_ids', [1]))[0] ?? 1) ?: 1;
    }

    /**
     * 计划（dry-run）：每个商品 → 将要做的动作，不写库。
     *
     * @return list<array{code: string, title: string, action: string, sku: string, price_cents: int}>
     */
    public function plan(?array $only = null): array
    {
        $out = [];
        foreach (self::products($only) as $p) {
            $exists = DB::table('mkt_products')->where('code', $p['code'])->exists();
            $out[] = ['code' => $p['code'], 'title' => $p['title'], 'type' => $p['product_type'], 'action' => $exists ? 'keep（已存在，只补缺）' : 'create DRAFT',
                'sku' => $p['sku']['sku_code'], 'pricing_mode' => $p['sku']['pricing_mode'], 'price_cents' => (int) $p['sku']['list_price_cents']];
        }

        return $out;
    }

    /**
     * 写库（幂等）。组合放在最后建（子项要先有）。
     *
     * @return array{products_inserted: int, products_kept: int, skus_inserted: int, links_inserted: int, bundle_items_set: int, warnings: list<string>}
     */
    public function seed(?array $only = null, int $operatorId = 0): array
    {
        $st = ['products_inserted' => 0, 'products_kept' => 0, 'skus_inserted' => 0, 'links_inserted' => 0, 'bundle_items_set' => 0, 'warnings' => []];
        $list = self::products($only);
        usort($list, static fn ($a, $b) => ($a['product_type'] === 'BUNDLE') <=> ($b['product_type'] === 'BUNDLE'));
        foreach ($list as $p) {
            DB::transaction(function () use ($p, $operatorId, &$st) {
                $this->seedOne($p, $operatorId, $st);
            });
        }

        return $st;
    }

    private function seedOne(array $p, int $operatorId, array &$st): void
    {
        $row = DB::table('mkt_products')->where('code', $p['code'])->first();
        if ($row !== null && (int) $row->owner_partner_id !== 0) {
            $st['warnings'][] = $p['code'].'：同编码商品已存在但不是平台自营，跳过';

            return;
        }
        if ($row === null) {
            $back = DB::table('mkt_categories')->where('code', $p['back_category'])->value('id');
            if ($back === null) {
                $st['warnings'][] = $p['code'].'：后台类目 '.$p['back_category'].' 不存在（先跑 CatalogSeeder）';
            }
            $id = $this->editor->createProduct([
                'code' => $p['code'], 'product_type' => $p['product_type'], 'bundle_kind' => $p['bundle_kind'] ?? null, 'title' => $p['title'], 'subtitle' => $p['subtitle'] ?? null,
                'description' => $p['subtitle'] ?? null, 'back_category_id' => $back, 'install_mode' => 'COPY', 'source_type' => 'platform',
                'meta' => ['seed' => ['batch' => 'first', 'blueprint' => $p['blueprint'] ?? null, 'source_system' => $p['source_system'] ?? null, 'version' => $p['version'] ?? null]],
            ], 0, self::platformCompanyId(), $operatorId);
            $st['products_inserted']++;
        } else {
            $id = (int) $row->id;
            $st['products_kept']++;
        }
        // 类目、标签：只补没有的关联，不删平台后来加的
        foreach ((array) ($p['front_categories'] ?? []) as $code) {
            $cid = DB::table('mkt_categories')->where('code', $code)->value('id');
            if ($cid === null) {
                $st['warnings'][] = $p['code'].'：前台类目 '.$code.' 不存在';

                continue;
            }
            if (! DB::table('mkt_product_categories')->where('product_id', $id)->where('category_id', $cid)->exists()) {
                DB::table('mkt_product_categories')->insert(['product_id' => $id, 'category_id' => (int) $cid]);
                $st['links_inserted']++;
            }
        }
        foreach ((array) ($p['tags'] ?? []) as $kind => $names) {
            foreach ((array) $names as $name) {
                $tid = DB::table('mkt_tags')->where('kind', $kind)->where('name', $name)->value('id');
                if ($tid !== null && ! DB::table('mkt_product_tags')->where('product_id', $id)->where('tag_id', $tid)->exists()) {
                    DB::table('mkt_product_tags')->insert(['product_id' => $id, 'tag_id' => (int) $tid]);
                    $st['links_inserted']++;
                }
            }
        }
        // 组合项：没有任何组合项时才建（平台改过就不动）；要在 SKU 之前建，SKU 价格会按组合硬线校验
        if ($p['product_type'] === 'BUNDLE' && ! DB::table('mkt_bundle_items')->where('bundle_product_id', $id)->exists()) {
            $items = [];
            foreach ((array) $p['children'] as $i => $c) {
                $child = DB::table('mkt_products')->where('code', $c['code'])->first();
                $sku = $child ? DB::table('mkt_skus')->where('product_id', $child->id)->whereNull('private_company_id')->orderBy('id')->first() : null;
                if ($sku === null) {
                    $st['warnings'][] = $p['code'].'：子商品 '.$c['code'].' 或它的 SKU 不存在，组合项没建';
                    $items = [];
                    break;
                }
                $items[] = ['child_product_id' => (int) $child->id, 'child_sku_id' => (int) $sku->id, 'is_core' => (bool) ($c['is_core'] ?? false), 'sort' => $i];
            }
            if ($items !== []) {
                $this->editor->saveBundleItems($id, $items);
                $st['bundle_items_set'] += count($items);
            }
        }
        $s = $p['sku'];
        if (! DB::table('mkt_skus')->where('sku_code', $s['sku_code'])->exists()) {
            $this->editor->saveSku($id, ['sku_code' => $s['sku_code'], 'name' => $s['name'], 'pricing_mode' => $s['pricing_mode'], 'install_mode' => 'COPY',
                'list_price_cents' => (int) $s['list_price_cents'], 'update_months' => $s['update_months'] ?? 12, 'max_instances' => 1, 'status' => 'ACTIVE']);
            $st['skus_inserted']++;
        }
    }

    /**
     * 打包（不提审、不上架）：对每个系统商品调 MB 的 Listings::build（→ installer package_export，带 G1–G4 机审），
     * 产出 DRAFT 版本记录；build.done 回来后版本带包哈希与清单。
     * $map：商品编码 → {system_id（平台企业里的源系统 id，必填）, roles?: [{key,name,members:[iam_user_id]}], version?, changelog?}
     * 前置：平台企业里已按 server/seed/market/systems/<slug>.json 搭好源系统；installer 已配好签名密钥（27 生成）。
     *
     * @return list<array{code: string, result: string, build?: array<string, mixed>}>
     */
    public function package(array $map, ?array $only = null, int $operatorId = 0, bool $dryRun = false): array
    {
        $out = [];
        $seller = ['subject_id' => 0, 'company_id' => self::platformCompanyId(), 'platform' => true, 'membership_id' => null, 'categories_allowed' => [], 'name' => '平台官方'];
        foreach (self::products($only) as $p) {
            if ($p['product_type'] === 'BUNDLE' || ($p['version'] ?? null) === null) {
                $out[] = ['code' => $p['code'], 'result' => 'skip：组合没有安装包'];

                continue;
            }
            $m = (array) ($map[$p['code']] ?? []);
            $systemId = (int) ($m['system_id'] ?? 0);
            if ($systemId <= 0) {
                $out[] = ['code' => $p['code'], 'result' => 'skip：映射文件里没有 system_id（平台企业里的源系统「'.$p['source_system'].'」）'];

                continue;
            }
            $prod = DB::table('mkt_products')->where('code', $p['code'])->first();
            if ($prod === null) {
                $out[] = ['code' => $p['code'], 'result' => 'skip：商品还没建（先不带 --package 跑一次）'];

                continue;
            }
            $version = (string) ($m['version'] ?? $p['version']);
            if (DB::table('mkt_product_versions')->where('product_id', $prod->id)->where('version', $version)->exists()) {
                $out[] = ['code' => $p['code'], 'result' => 'skip：版本 '.$version.' 已有记录（重打请换版本号或在商品页处理）'];

                continue;
            }
            if ($dryRun) {
                $out[] = ['code' => $p['code'], 'result' => 'plan：package_export system_id='.$systemId.' version='.$version];

                continue;
            }
            try {
                $b = app(Listings::class)->build((int) $prod->id, ['version' => $version, 'system_id' => $systemId, 'roles' => array_values((array) ($m['roles'] ?? [])),
                    'changelog' => $m['changelog'] ?? '首批自营商品首个版本'], $seller, $operatorId);
                $out[] = ['code' => $p['code'], 'result' => 'building', 'build' => $b];
            } catch (MarketException $e) {
                $out[] = ['code' => $p['code'], 'result' => 'error：'.$e->getMessage()];
            }
        }

        return $out;
    }
}
