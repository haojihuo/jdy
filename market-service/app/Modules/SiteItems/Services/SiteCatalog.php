<?php

namespace App\Modules\SiteItems\Services;

use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Q5 浏览列表（site-service SiteMarket\Market\MarketClient::siteItems 的口径）：
 *   GET /api/v1/internal/market/site-items?subtype=site_theme|site_section&q=&page=&size=&owner=platform|partner
 *   → {items:[{product_id, product_code, subtype, kind, item_key, title, summary, cover, screenshots[], owner, owner_name, price_mode,
 *              price_from_cents, pricing_mode, category, industry[], tags[], rating, sales, version, themes[], section_type, variants[], builtin}], total, page, size}
 * 只列在售（ON_SALE）且当前版本有素材包的商品；item_key = 当前版本的站点键（= Q2 installed_key / 官方内置键）。
 * 截图给公开地址 /api/v1/market/public/site-items/{code}/shots/{n}（只出在售商品当前版本、清单内图片，无需登录）。
 */
final class SiteCatalog
{
    public function browse(array $f): array
    {
        $page = max(1, (int) ($f['page'] ?? 1));
        $size = min(100, max(1, (int) ($f['size'] ?? 60)));
        $q = DB::table('mkt_products as p')->join('mks_site_packages as s', 's.version_id', '=', 'p.current_version_id')
            ->where('p.product_type', 'TEMPLATE')->whereIn('p.template_subtype', SiteTypes::SUBTYPES)->where('p.status', 'ON_SALE');
        if (! empty($f['subtype']) && SiteTypes::isSiteSubtype((string) $f['subtype'])) {
            $q->where('p.template_subtype', (string) $f['subtype']);
        }
        if (($f['owner'] ?? '') === 'platform') {
            $q->where('p.owner_partner_id', 0);
        } elseif (($f['owner'] ?? '') === 'partner') {
            $q->where('p.owner_partner_id', '>', 0);
        }
        if (($kw = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($kw, 0, 40)).'%';
            $q->where(fn ($w) => $w->where('p.title', 'like', $like)->orWhere('p.subtitle', 'like', $like));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByRaw('p.owner_partner_id = 0 desc')->orderByDesc('p.sales_count')->orderByDesc('p.id')->forPage($page, $size)
            ->get(['p.id', 'p.code', 'p.title', 'p.subtitle', 'p.icon', 'p.media', 'p.template_subtype', 'p.owner_partner_id', 'p.sales_count', 'p.current_version_id',
                's.site_key', 's.section_type', 's.variants', 's.themes', 's.screenshots', 's.builtin', 's.manifest']);
        $ids = $rows->pluck('id')->all();
        $skus = DB::table('mkt_skus')->whereIn('product_id', $ids ?: [0])->where('status', 'ACTIVE')->whereNull('private_company_id')
            ->orderBy('list_price_cents')->get(['product_id', 'list_price_cents', 'pricing_mode'])->groupBy('product_id');
        $cats = DB::table('mkt_product_categories as pc')->join('mkt_categories as c', 'c.id', '=', 'pc.category_id')->whereIn('pc.product_id', $ids ?: [0])
            ->where('c.kind', 'FRONT')->orderBy('c.sort')->get(['pc.product_id', 'c.name'])->groupBy('product_id');
        $vers = DB::table('mkt_product_versions')->whereIn('id', $rows->pluck('current_version_id')->filter()->all() ?: [0])->pluck('version', 'id');
        $items = [];
        foreach ($rows as $r) {
            $meta = Clock::decode($r->manifest);
            $shots = [];
            foreach (array_keys(Clock::decode($r->screenshots)) as $n) {
                $shots[] = '/api/v1/market/public/site-items/'.rawurlencode((string) $r->code).'/shots/'.$n;
            }
            $cheap = ($skus[$r->id] ?? collect())->first();
            $from = $cheap !== null ? (int) $cheap->list_price_cents : null;
            $items[] = ['product_id' => (int) $r->id, 'product_code' => $r->code, 'subtype' => $r->template_subtype, 'kind' => SiteTypes::kindOf((string) $r->template_subtype),
                'item_key' => $r->site_key, 'title' => $r->title, 'summary' => (string) ($r->subtitle ?? ($meta['description'] ?? '')),
                'cover' => self::cover($r) ?? ($shots[0] ?? null), 'screenshots' => array_slice($shots, 0, 8),
                'owner' => SiteTypes::owner((int) $r->owner_partner_id), 'owner_name' => (int) $r->owner_partner_id === 0 ? '平台官方' : '',
                'price_mode' => $from === null || $from === 0 ? 'free' : 'paid', 'price_from_cents' => $from, 'pricing_mode' => $cheap->pricing_mode ?? null,
                'category' => (string) ($cats[$r->id][0]->name ?? ($meta['category'] ?? '')), 'industry' => (array) ($meta['industry'] ?? []), 'tags' => (array) ($meta['tags'] ?? []),
                'rating' => null, 'sales' => (int) $r->sales_count, 'version' => (string) ($vers[$r->current_version_id] ?? ''),
                'themes' => Clock::decode($r->themes), 'section_type' => $r->section_type, 'variants' => Clock::decode($r->variants), 'builtin' => $r->builtin === '1',
                'distribution_rate' => null];
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'size' => $size];
    }

    /** 商品图标 / 首张媒体，只要 https:// 或站内 / 路径（同 Q5 safeUrl） */
    private static function cover(object $r): ?string
    {
        $cands = [$r->icon];
        foreach (Clock::decode($r->media) as $m) {
            $cands[] = is_array($m) ? ($m['url'] ?? null) : $m;
        }
        foreach ($cands as $u) {
            if (is_string($u) && strlen($u) <= 1000 && (str_starts_with($u, 'https://') || (str_starts_with($u, '/') && ! str_starts_with($u, '//')))) {
                return $u;
            }
        }

        return null;
    }
}
