<?php

namespace App\Modules\Service\SiteBuild;

use Illuminate\Support\Facades\DB;

/**
 * 「官网建设」服务（契约 product/29 J1 ③ / J5；Q3）。类目由 Q1 建（服务类目「官网建设」），这里只负责：
 *   - 认出官网建设服务商品：SERVICE 且（service_kind = site_build，或挂在 config market_ms2.site_build.category_codes 里的前台 / 后台类目上）；
 *   - 里程碑模板：需求确认 → 初稿 → 修改 → 上线验收（SKU 没自定义里程碑时用它，WorkOrders::createForLine 里加了一行）；
 *   - 建单后提醒买家去「官网 → 授权管理」授权服务商（J5：不走合作伙伴委托 / 影子成员，单独由 site-service 的代建授权管）。
 */
final class SiteBuild
{
    public const SERVICE_KIND = 'site_build';

    /** 百分比合计 100（WorkOrders::createMilestones 的格式 [{name, pct}]） */
    public const MILESTONES = [
        ['name' => '需求确认', 'pct' => 20, 'desc' => '确认栏目、风格、素材清单与上线时间'],
        ['name' => '初稿', 'pct' => 30, 'desc' => '首页与主要栏目页初稿，客户在官网后台预览'],
        ['name' => '修改', 'pct' => 30, 'desc' => '按客户意见修改（含两轮以内的调整）'],
        ['name' => '上线验收', 'pct' => 20, 'desc' => '客户确认发布上线，验收通过'],
    ];

    /** @param  array<string, mixed>  $product  Catalog::product() 的形状（至少 id、product_type、service_kind / back_category_id） */
    public static function isSiteBuild(array $product): bool
    {
        if (strtoupper((string) ($product['product_type'] ?? '')) !== 'SERVICE') {
            return false;
        }
        if ((string) ($product['service_kind'] ?? '') === self::SERVICE_KIND || (string) ($product['meta']['service_kind'] ?? '') === self::SERVICE_KIND) {
            return true;
        }
        $codes = array_values(array_filter((array) config('market_ms2.site_build.category_codes', []), 'is_string'));
        if ($codes === [] || (int) ($product['id'] ?? 0) <= 0) {
            return false;
        }
        $ids = DB::table('mkt_categories')->whereIn('code', $codes)->pluck('id')->map(fn ($v) => (int) $v)->all();
        if ($ids === []) {
            return false;
        }
        if (in_array((int) ($product['back_category_id'] ?? 0), $ids, true)) {
            return true;
        }

        return DB::table('mkt_product_categories')->where('product_id', (int) $product['id'])->whereIn('category_id', $ids)->exists();
    }

    /** SKU 自带的里程碑优先；空的、且是官网建设服务 → 用模板 */
    public static function milestonesFor(array $product, array $skuMilestones): array
    {
        if ($skuMilestones !== [] || ! self::isSiteBuild($product)) {
            return $skuMilestones;
        }

        return array_map(fn ($m) => ['name' => $m['name'], 'pct' => $m['pct']], self::MILESTONES);
    }

    /**
     * 某企业买过的官网建设服务单（site-service 授权候选用）。
     *
     * @return list<array<string, mixed>>
     */
    public static function workOrdersOf(int $companyId): array
    {
        $rows = DB::table('mkv_work_orders as w')->join('mkt_products as p', 'p.id', '=', 'w.product_id')
            ->where('w.company_id', $companyId)->where('p.product_type', 'SERVICE')->where('w.owner_partner_id', '>', 0)
            ->orderByDesc('w.id')->limit(100)
            ->get(['w.wo_no', 'w.title', 'w.status', 'w.owner_partner_id', 'w.owner_company_id', 'w.product_id', 'w.created_at',
                'p.product_type', 'p.service_kind', 'p.back_category_id', 'p.id']);
        $out = [];
        foreach ($rows as $r) {
            if (! self::isSiteBuild((array) $r)) {
                continue;
            }
            $out[] = [
                'wo_no' => (string) $r->wo_no, 'title' => (string) $r->title, 'status' => (string) $r->status,
                'owner_partner_id' => (int) $r->owner_partner_id, 'owner_company_id' => (int) $r->owner_company_id,
                'final' => in_array((string) $r->status, ['COMPLETED', 'TERMINATED', 'CLOSED_REFUNDED'], true),
                'created_at' => $r->created_at,
            ];
        }

        return $out;
    }
}
