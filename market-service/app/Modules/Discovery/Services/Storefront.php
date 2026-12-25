<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Core\Services\Features;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 市场首页与规则推荐（M1 §6.1 / §6.4，一期规则推荐，二期再加协同过滤）。
 * 所有列表都只取索引里的在售商品；「已有 N 家在用」少于 5 家隐藏（card() 统一处理）；K14 关着时不出独立服务商品。
 */
final class Storefront
{
    public function __construct(private readonly Search $search, private readonly Curation $curation, private readonly DiscoverySettings $settings, private readonly Features $features) {}

    public function home(int $companyId, array $viewer): array
    {
        $since7 = Clock::now()->subDays(7)->toDateString();

        return [
            'hot_terms' => DB::table('mks_query_stats')->where('day', '>=', $since7)->where('zero_count', 0)->groupBy('term')->selectRaw('term, sum(searches) as s')
                ->orderByDesc('s')->limit(8)->pluck('term')->all(),
            'banners' => $this->curation->activeSlots('BANNER', $viewer, Curation::BANNER_MAX),
            'recommend_slots' => $this->curation->activeSlots('RECOMMEND', $viewer, 8),
            'for_you' => $this->recommend('home', $companyId, $viewer, 8),
            'categories' => $this->categories(),
            'topics' => $this->curation->activeTopics($viewer, 4),
            'hot' => $this->cards($this->ids(fn ($q) => $q->orderByDesc('r.base_score'), 8)),
            'new' => $this->cards($this->ids(fn ($q) => $q->orderByDesc('d.listed_at'), 8), true),
            'free' => $this->cards($this->ids(fn ($q) => Search::wherePriced($q)->where('d.min_price_cents', 0)->orderByDesc('r.base_score'), 8)),
            'bundles' => $this->cards($this->ids(fn ($q) => $q->where('d.product_type', 'BUNDLE')->orderByDesc('r.base_score'), 6)),
            'partners' => $this->topPartners(6),
            'not_found' => Search::fallbacks(''),
        ];
    }

    /** 前台类目树（一级 + 二级）+ 在售数 */
    public function categories(): array
    {
        $cats = DB::table('mkt_categories')->where('kind', 'FRONT')->where('status', 'ACTIVE')->orderBy('sort')->orderBy('id')->get(['id', 'parent_id', 'code', 'name', 'icon']);
        $count = [];
        foreach (DB::table('mks_search_docs')->whereNotNull('category_ids')->pluck('category_ids') as $s) {
            foreach (array_filter(explode(',', (string) $s)) as $c) {
                $count[(int) $c] = ($count[(int) $c] ?? 0) + 1;
            }
        }
        $tree = [];
        foreach ($cats->whereNull('parent_id') as $c) {
            $children = $cats->where('parent_id', $c->id)->map(fn ($x) => ['id' => (int) $x->id, 'code' => $x->code, 'name' => $x->name, 'icon' => $x->icon, 'count' => $count[(int) $x->id] ?? 0])->values()->all();
            $tree[] = ['id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'icon' => $c->icon, 'count' => ($count[(int) $c->id] ?? 0) + array_sum(array_column($children, 'count')), 'children' => $children];
        }

        return $tree;
    }

    /**
     * 规则推荐场景：
     *   home       同行业热门 + 未拥有（行业由前端带；没有行业就按全场热度）
     *   missing    「你的系统还缺什么」：依赖本企业已拥有商品的增强件（模板 / AI 小工具 / 加购件），未拥有
     *   similar    同类商品：同类型且同前台类目
     *   co_bought  买了它的企业还买了（共同购买，按企业去重计数）
     *   new_company 新注册企业「开箱即用」：定向新企业的专题 + 免费热门
     */
    public function recommend(string $scene, int $companyId, array $viewer, int $limit = 8, ?int $productId = null): array
    {
        $owned = $companyId > 0 ? Search::ownedIds($companyId) : [];
        switch ($scene) {
            case 'missing':
                if ($owned === []) {
                    return [];
                }
                $ids = [];
                foreach (DB::table('mks_search_docs')->whereNotNull('depends')->whereNotIn('product_id', $owned)->get(['product_id', 'depends']) as $d) {
                    if (array_intersect(Search::dependsOn($d->depends), $owned) !== []) {
                        $ids[] = (int) $d->product_id;
                    }
                }

                return $this->cards($this->ids(fn ($q) => $q->whereIn('d.product_id', $ids ?: [0])->orderByDesc('r.base_score'), $limit));
            case 'similar':
                $me = DB::table('mks_search_docs')->where('product_id', (int) $productId)->first();
                if ($me === null) {
                    return [];
                }
                $cats = array_filter(explode(',', (string) $me->category_ids));

                $ids = $this->ids(function ($q) use ($me, $cats) {
                    $q->where('d.product_type', $me->product_type)->where('d.product_id', '<>', $me->product_id);
                    $cats !== [] && $q->where(function ($w) use ($cats) {
                        foreach ($cats as $c) {
                            $w->orWhere('d.category_ids', 'like', '%,'.(int) $c.',%');
                        }
                    });
                    $q->orderByDesc('r.base_score');
                }, $limit);
                $boost = $this->search->promote(array_fill_keys($ids, true), 'detail_related');
                usort($ids, fn ($a, $b) => (isset($boost[$b]) <=> isset($boost[$a])) ?: (array_search($a, $ids, true) <=> array_search($b, $ids, true)));

                return array_map(fn ($c) => ['promoted' => isset($boost[$c['product_id']])] + $c, $this->cards($ids));
            case 'co_bought':
                $buyers = DB::table('lic_licenses')->where('product_id', (int) $productId)->where('type', '<>', 'TRIAL')->distinct()->limit(2000)->pluck('company_id');
                if ($buyers->count() < 2) {
                    return [];
                }
                $top = DB::table('lic_licenses')->whereIn('company_id', $buyers)->where('product_id', '<>', (int) $productId)->where('type', '<>', 'TRIAL')
                    ->whereNotIn('product_id', $owned ?: [0])->groupBy('product_id')->selectRaw('product_id, count(distinct company_id) as c')->orderByDesc('c')->limit($limit * 2)
                    ->pluck('product_id')->map(fn ($x) => (int) $x)->all();
                $live = DB::table('mks_search_docs')->whereIn('product_id', $top ?: [0])->pluck('product_id')->map(fn ($x) => (int) $x)->flip()->all();

                return $this->cards(array_slice(array_values(array_filter($top, fn ($id) => isset($live[$id]))), 0, $limit));
            case 'new_company':
                return ['topics' => $this->curation->activeTopics(['company_age_days' => 0] + $viewer, 4),
                    'items' => $this->cards($this->ids(fn ($q) => Search::wherePriced($q)->where('d.min_price_cents', 0)->whereNotIn('d.product_id', $owned ?: [0])->orderByDesc('r.base_score'), $limit))];
            default:
                $industry = (string) ($viewer['industry'] ?? '');
                $ids = $this->ids(function ($q) use ($owned, $industry) {
                    $q->whereNotIn('d.product_id', $owned ?: [0]);
                    if ($industry !== '') {
                        // 同行业的排前面，其余按热度补齐
                        $q->orderByRaw('case when d.industry_tags like ? then 0 else 1 end', ['%,'.str_replace(['%', '_'], ['\%', '\_'], $industry).',%']);
                    }
                    $q->orderByDesc('r.base_score');
                }, $limit * 2);
                $boost = $this->search->promote(array_fill_keys($ids, true), 'home');
                // 推荐位的付费推广：同样 ≤ 3 个、必须标记；只在候选里前移，不引入候选外商品
                usort($ids, fn ($a, $b) => (isset($boost[$b]) <=> isset($boost[$a])) ?: (array_search($a, $ids, true) <=> array_search($b, $ids, true)));

                return array_map(fn ($c) => ['promoted' => isset($boost[$c['product_id']])] + $c, $this->cards(array_slice($ids, 0, $limit)));
        }
    }

    /** 优质服务商：在售商品的伙伴按伙伴分项（离线算好的）排，取前 N；只给名称与在售数，详情跳「服务商」名录 */
    public function topPartners(int $limit): array
    {
        return DB::table('mks_search_docs as d')->leftJoin('mks_rank_scores as r', 'r.product_id', '=', 'd.product_id')->where('d.owner_partner_id', '>', 0)
            ->groupBy('d.owner_partner_id')->selectRaw('d.owner_partner_id, max(d.partner_name) as name, count(*) as on_sale, max(r.partner) as p')
            ->orderByDesc('p')->orderByDesc('on_sale')->limit($limit)->get()
            ->map(fn ($x) => ['partner_id' => (int) $x->owner_partner_id, 'name' => $x->name, 'on_sale' => (int) $x->on_sale])->all();
    }

    /** @return list<int> */
    private function ids(callable $scope, int $limit): array
    {
        $q = DB::table('mks_search_docs as d')->leftJoin('mks_rank_scores as r', 'r.product_id', '=', 'd.product_id');
        $this->features->on('service_standalone') || $q->where('d.product_type', '<>', 'SERVICE');
        $scope($q);

        return $q->orderByDesc('d.product_id')->limit($limit)->pluck('d.product_id')->map(fn ($x) => (int) $x)->all();
    }

    /** @param list<int> $ids 保持传入顺序 */
    public function cards(array $ids, bool $markNew = false): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('mks_search_docs as d')->leftJoin('mks_rank_scores as r', 'r.product_id', '=', 'd.product_id')->join('mkt_products as p', 'p.id', '=', 'd.product_id')
            ->whereIn('d.product_id', $ids)->get(['d.*', 'p.code', 'p.icon', 'p.sales_count', 'r.bayes_rating', 'r.rating_count', 'r.install_companies'])->keyBy('product_id');
        $cut = Clock::now()->subDays(DiscoverySettings::NEW_DAYS);
        $out = [];
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $d = $rows[$id];
                $out[] = $this->search->card($d, $d->listed_at !== null && (Clock::parse((string) $d->listed_at)?->gt($cut) ?? false));
            }
        }

        return $out;
    }
}
