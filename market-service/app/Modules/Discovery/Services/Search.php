<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Core\Contracts\PromotedListings;
use App\Modules\Core\Services\Features;
use App\Modules\Discovery\Support\Text;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 搜索（M1 §6.3 + M3 §7）：
 *   1) 归一 + 同义词展开；
 *   2) 召回 = 字段词表（精确 / 前缀，B-tree）∪ 全文（MySQL ngram MATCH；sqlite 退回 LIKE）；
 *   3) 打分 = w.text·相关度 + 离线 base_score（热度 / 质量 / 评价 / 伙伴 / 新品 − 惩罚）+ w.match·企业匹配；
 *   4) 付费推广只在页内重排：加权 ≤ 15%、每页 ≤ 3 个且必须标 promoted（不能把商品挤出页外，也不能挤掉自然结果）；
 *   5) 记搜索词统计（零结果 / 低结果 → 需求热词）。
 * 规模按 M3 §7「千级商品、一年 < 1 万」设计：候选上限 1000，在 PHP 里排序分页；超出门槛时换引擎（T1）。
 */
final class Search
{
    public const SORTS = ['default', 'sales', 'new', 'price_asc', 'price_desc', 'rating'];

    private const MAX_CANDIDATES = 1000;

    public function __construct(private readonly DiscoverySettings $settings, private readonly Features $features) {}

    /** 查询词展开：原词 + 同义词（双向：主词→同义词，同义词→主词及其同组） */
    public function expand(string $q): array
    {
        $tokens = array_values(array_filter(preg_split('/\s+/u', trim($q)) ?: [], static fn ($t) => Text::norm($t) !== ''));
        $out = [];
        foreach ($tokens as $t) {
            $out[Text::norm($t)] = $t;
        }
        if ($out === []) {
            return [];
        }
        $norms = array_keys($out);
        foreach (DB::table('mks_synonyms')->get(['term', 'synonyms']) as $row) {
            $group = array_merge([(string) $row->term], array_map('strval', Clock::decode($row->synonyms)));
            $gn = array_map([Text::class, 'norm'], $group);
            if (array_intersect($gn, $norms) !== []) {
                foreach ($group as $i => $g) {
                    $out[$gn[$i]] ??= $g;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $f  q, type, category_id, price_min, price_max, free, pricing_mode, industry, rating_min, installable, sort, page, size
     */
    public function search(array $f, int $companyId): array
    {
        $q = trim((string) ($f['q'] ?? ''));
        $sort = in_array($f['sort'] ?? 'default', self::SORTS, true) ? (string) ($f['sort'] ?? 'default') : 'default';
        $page = max(1, (int) ($f['page'] ?? 1));
        $size = min(50, max(1, (int) ($f['size'] ?? 20)));
        $w = $this->settings->weights();
        $terms = $this->expand($q);

        $base = $this->filtered($f, $companyId);
        $facetBase = $this->filtered(array_diff_key($f, ['type' => 1]), $companyId);
        $hits = [];
        $rel = [];
        if ($terms !== []) {
            [$rel, $hits] = $this->recall($terms, (clone $base));
            $ids = array_keys($rel);
        } else {
            $ids = (clone $base)->orderByDesc('d.listed_at')->limit(self::MAX_CANDIDATES)->pluck('d.product_id')->map(fn ($x) => (int) $x)->all();
        }
        $docs = $ids === [] ? collect() : DB::table('mks_search_docs as d')->leftJoin('mks_rank_scores as r', 'r.product_id', '=', 'd.product_id')
            ->join('mkt_products as p', 'p.id', '=', 'd.product_id')->whereIn('d.product_id', $ids)
            ->get(['d.*', 'p.code', 'p.icon', 'p.sales_count', 'r.base_score', 'r.bayes_rating', 'r.rating_count', 'r.install_companies'])->keyBy('product_id');
        if (isset($f['rating_min']) && is_numeric($f['rating_min'])) {
            $docs = $docs->filter(fn ($d) => (int) $d->rating_count >= DiscoverySettings::MIN_RATINGS_SHOWN && (float) $d->bayes_rating >= (float) $f['rating_min']);
        }
        $industry = trim((string) ($f['industry'] ?? ''));
        $now = Clock::now();
        $scored = [];
        foreach ($docs as $pid => $d) {
            $isNew = $d->listed_at !== null && Clock::parse((string) $d->listed_at)?->gt($now->subDays(DiscoverySettings::NEW_DAYS));
            // 没算过离线分的新商品：先给新品加权，等当晚 market:rank 补齐
            $baseScore = $d->base_score !== null ? (float) $d->base_score : ($isNew ? $w['fresh'] : 0.0);
            $match = $industry !== '' && str_contains((string) $d->industry_tags, ','.$industry.',') ? 1.0 : 0.0;
            $scored[(int) $pid] = ['score' => $w['text'] * ($rel[(int) $pid] ?? 0.0) + $baseScore + $w['match'] * $match, 'doc' => $d, 'is_new' => (bool) $isNew];
        }
        uasort($scored, function ($a, $b) use ($sort) {
            $da = $a['doc'];
            $db = $b['doc'];

            return match ($sort) {
                'sales' => [(int) $db->sales_count, $b['score']] <=> [(int) $da->sales_count, $a['score']],
                'new' => [(string) $db->listed_at, (int) $db->product_id] <=> [(string) $da->listed_at, (int) $da->product_id],
                // 没有标价的（只能询价、规格全停用）两种价格排序都放最后
                'price_asc' => [! self::hasPrice($da), (int) $da->min_price_cents, -$a['score']] <=> [! self::hasPrice($db), (int) $db->min_price_cents, -$b['score']],
                'price_desc' => [! self::hasPrice($da), (int) $db->min_price_cents, $b['score']] <=> [! self::hasPrice($db), (int) $da->min_price_cents, $a['score']],
                'rating' => [(float) $db->bayes_rating, (int) $db->rating_count] <=> [(float) $da->bayes_rating, (int) $da->rating_count],
                default => [$b['score'], (int) $db->product_id] <=> [$a['score'], (int) $da->product_id],
            };
        });
        $total = count($scored);
        $slice = array_slice($scored, ($page - 1) * $size, $size, true);
        $promoted = $sort === 'default' ? $this->promote($slice, $terms === [] && ! empty($f['category_id']) ? 'category' : 'search') : [];
        if ($promoted !== []) {
            uasort($slice, fn ($a, $b) => [$b['score'] * (1 + ($promoted[(int) $b['doc']->product_id] ?? 0)), (int) $b['doc']->product_id]
                <=> [$a['score'] * (1 + ($promoted[(int) $a['doc']->product_id] ?? 0)), (int) $a['doc']->product_id]);
        }
        $items = [];
        foreach ($slice as $pid => $s) {
            $items[] = $this->card($s['doc'], $s['is_new'], isset($promoted[$pid]), $hits[$pid] ?? []);
        }
        if ($q !== '' && $page === 1) {
            $this->record($q, $total, $companyId);
        }
        $facets = (clone $facetBase)->selectRaw('d.product_type, count(*) as c')->groupBy('d.product_type')->pluck('c', 'd.product_type')->map(fn ($x) => (int) $x)->all();

        return ['total' => $total, 'page' => $page, 'size' => $size, 'sort' => $sort, 'items' => $items, 'facets' => ['product_type' => $facets],
            'expanded' => array_values($terms), 'fallbacks' => $total > 0 ? null : self::fallbacks($q)];
    }

    /** 搜不到怎么办（M1 §6.5）：让 AI 生成 / 找服务商定制 / 有了通知我 */
    public static function fallbacks(string $q): array
    {
        return ['ai_generate' => ['prompt' => $q], 'find_partner' => ['keyword' => $q], 'notify_me' => ['keyword' => $q]];
    }

    /** 联想：标题包含 + 字段词前缀 + 热词前缀，各取前几条 */
    public function suggest(string $q): array
    {
        $n = Text::norm($q);
        if ($n === '') {
            return ['titles' => [], 'terms' => [], 'hot' => []];
        }
        $like = Text::like($n);
        $titles = DB::table('mks_search_docs')->where('title', 'like', '%'.Text::like(trim($q)).'%')->orderByDesc('listed_at')->limit(5)->get(['product_id', 'title'])
            ->map(fn ($r) => ['product_id' => (int) $r->product_id, 'title' => $r->title])->all();
        $terms = DB::table('mks_search_terms')->where('norm_term', 'like', $like.'%')->whereIn('source', ['field', 'form', 'tool', 'print'])
            ->groupBy('term', 'source')->selectRaw('term, source, count(*) as c')->orderByDesc('c')->limit(8)->get()
            ->map(fn ($r) => ['term' => $r->term, 'source' => $r->source, 'products' => (int) $r->c])->all();
        $hot = DB::table('mks_query_stats')->where('norm_term', 'like', $like.'%')->where('day', '>=', Clock::now()->subDays(30)->toDateString())
            ->groupBy('term')->selectRaw('term, sum(searches) as s')->orderByDesc('s')->limit(5)->pluck('term')->all();

        return ['titles' => $titles, 'terms' => $terms, 'hot' => $hot];
    }

    /** 「市场已有 N 个现成应用」（AI 生成页提示，M1 §6.4） */
    public function countFor(string $q, int $companyId): array
    {
        $terms = $this->expand($q);
        if ($terms === []) {
            return ['count' => 0, 'top' => []];
        }
        [$rel] = $this->recall($terms, $this->filtered([], $companyId));
        arsort($rel);
        $top = array_slice(array_keys($rel), 0, 3);
        $titles = DB::table('mks_search_docs')->whereIn('product_id', $top)->pluck('title', 'product_id');

        return ['count' => count($rel), 'top' => array_map(fn ($id) => ['product_id' => $id, 'title' => $titles[$id] ?? null], $top)];
    }

    /** 索引里这件商品有没有标价：只剩询价规格、或一个能买的规格都没有 = 没有（那时 min_price_cents 存的 0 不是免费） */
    public static function hasPrice(object $d): bool
    {
        return trim(str_replace(',QUOTE,', ',', (string) $d->pricing_modes), ',') !== '';
    }

    /** 同上，写成查询条件 */
    public static function wherePriced($q)
    {
        return $q->whereNotNull('d.pricing_modes')->where('d.pricing_modes', '<>', ',QUOTE,');
    }

    /** 卡片形状（首页、推荐、专题共用）。min_price_cents = null：没有标价，页面显示「询价」或「查看详情」 */
    public function card(object $d, bool $isNew = false, bool $promoted = false, array $hits = []): array
    {
        $ratingCount = (int) ($d->rating_count ?? 0);
        $installs = (int) ($d->install_companies ?? 0);

        return ['product_id' => (int) $d->product_id, 'code' => $d->code ?? null, 'title' => $d->title, 'subtitle' => $d->subtitle, 'icon' => $d->icon ?? null,
            'product_type' => $d->product_type, 'bundle_kind' => $d->bundle_kind, 'owner_partner_id' => (int) $d->owner_partner_id, 'partner_name' => $d->partner_name,
            'min_price_cents' => self::hasPrice($d) ? (int) $d->min_price_cents : null, 'free' => self::hasPrice($d) && (int) $d->min_price_cents === 0,
            'pricing_modes' => array_values(array_filter(explode(',', (string) $d->pricing_modes))),
            'rating' => $ratingCount >= DiscoverySettings::MIN_RATINGS_SHOWN && $d->bayes_rating !== null ? round((float) $d->bayes_rating, 1) : null, 'rating_count' => $ratingCount,
            'install_companies' => $installs >= DiscoverySettings::MIN_INSTALLS_SHOWN ? $installs : null, 'sales_count' => (int) ($d->sales_count ?? 0),
            'form_count' => (int) $d->form_count, 'field_count' => (int) $d->field_count, 'is_new' => $isNew, 'promoted' => $promoted,
            'hits' => array_slice($hits, 0, 3)];
    }

    /** 基础过滤（不含相关度）：类型、类目、价格、免费、定价模式、行业、我能直接装、K14 */
    private function filtered(array $f, int $companyId)
    {
        $q = DB::table('mks_search_docs as d');
        if (! empty($f['type'])) {
            $q->whereIn('d.product_type', array_filter(explode(',', strtoupper((string) $f['type']))));
        }
        if (! $this->features->on('service_standalone')) {
            // K14：服务商品不能单独卖时，搜索结果里不出独立服务商品（只作为软服一体组合的组成展示）
            $q->where('d.product_type', '<>', 'SERVICE');
        }
        if (! empty($f['category_id'])) {
            $cid = (int) $f['category_id'];
            $cids = array_merge([$cid], DB::table('mkt_categories')->where('parent_id', $cid)->pluck('id')->map(fn ($x) => (int) $x)->all());
            $q->where(function ($w) use ($cids) {
                foreach ($cids as $c) {
                    $w->orWhere('d.category_ids', 'like', '%,'.$c.',%');
                }
            });
        }
        isset($f['price_min']) && is_numeric($f['price_min']) && self::wherePriced($q)->where('d.min_price_cents', '>=', (int) $f['price_min']);
        isset($f['price_max']) && is_numeric($f['price_max']) && self::wherePriced($q)->where('d.min_price_cents', '<=', (int) $f['price_max']);
        ! empty($f['free']) && filter_var($f['free'], FILTER_VALIDATE_BOOL) && self::wherePriced($q)->where('d.min_price_cents', 0);
        ! empty($f['pricing_mode']) && $q->where('d.pricing_modes', 'like', '%,'.Text::like(strtoupper((string) $f['pricing_mode'])).',%');
        ! empty($f['partner_id']) && $q->where('d.owner_partner_id', (int) $f['partner_id']);
        if (! empty($f['installable']) && filter_var($f['installable'], FILTER_VALIDATE_BOOL) && $companyId > 0) {
            // 「我能直接装」一期口径：依赖的商品本企业都已拥有（套餐名额 / 表单数的预检要调 installer，放在详情页逐个做）
            $owned = self::ownedIds($companyId);
            $blocked = [];
            foreach ((clone $q)->whereNotNull('d.depends')->get(['d.product_id', 'd.depends']) as $row) {
                if (array_diff(self::dependsOn($row->depends), $owned) !== []) {
                    $blocked[] = (int) $row->product_id;
                }
            }
            $blocked !== [] && $q->whereNotIn('d.product_id', $blocked);
        }

        return $q;
    }

    /** depends.products 两种写法都认：[12, 13] 或 [{product_id: 12}, ...] @return list<int> */
    public static function dependsOn(mixed $depends): array
    {
        $out = [];
        foreach ((array) (Clock::decode($depends)['products'] ?? []) as $x) {
            $id = is_array($x) ? (int) ($x['product_id'] ?? $x['id'] ?? 0) : (int) $x;
            $id > 0 && $out[] = $id;
        }

        return $out;
    }

    /** @return list<int> 企业已拥有（非试用、未终止）的商品 */
    public static function ownedIds(int $companyId): array
    {
        return DB::table('lic_licenses')->where('company_id', $companyId)->whereIn('state', ['ACTIVE', 'GRACE'])->where('type', '<>', 'TRIAL')
            ->distinct()->pluck('product_id')->map(fn ($x) => (int) $x)->all();
    }

    /**
     * 召回 + 相关度（0~1）与字段命中。
     *
     * @param  array<string, string>  $terms  norm => 原词
     * @return array{0: array<int, float>, 1: array<int, list<array>>}
     */
    private function recall(array $terms, $base): array
    {
        $allowed = (clone $base)->limit(20000)->pluck('d.product_id')->map(fn ($x) => (int) $x)->flip()->all();
        $rel = [];
        $hits = [];
        // 1) 字段词表：精确命中权重高于前缀
        foreach ($terms as $n => $orig) {
            $rows = DB::table('mks_search_terms')->where(fn ($w) => $w->where('norm_term', $n)->orWhere('norm_term', 'like', Text::like($n).'%'))
                ->orderByDesc('weight')->limit(3000)->get(['product_id', 'term', 'norm_term', 'source', 'location', 'weight']);
            foreach ($rows as $t) {
                $pid = (int) $t->product_id;
                if (! isset($allowed[$pid])) {
                    continue;
                }
                $s = ($t->norm_term === $n ? 0.6 : 0.4) + 0.05 * (int) $t->weight;
                $rel[$pid] = max($rel[$pid] ?? 0, min(1.0, $s));
                if (count($hits[$pid] ?? []) < 3) {
                    $hits[$pid][] = ['term' => $t->term, 'source' => $t->source, 'location' => $t->location];
                }
            }
        }
        // 2) 全文：MySQL ngram；其他驱动 / 全文出错退回 LIKE
        $text = [];
        if (DB::getDriverName() === 'mysql') {
            try {
                $against = implode(' ', array_filter(array_map([Text::class, 'boolean'], array_values($terms))));
                if ($against !== '') {
                    $text = (clone $base)->whereRaw('MATCH(d.title, d.subtitle, d.tags, d.body) AGAINST(? IN BOOLEAN MODE)', [$against])
                        ->selectRaw('d.product_id, MATCH(d.title, d.subtitle, d.tags, d.body) AGAINST(? IN BOOLEAN MODE) as s', [$against])
                        ->orderByDesc('s')->limit(self::MAX_CANDIDATES)->pluck('s', 'd.product_id')->map(fn ($x) => (float) $x)->all();
                }
            } catch (Throwable $e) {
                Log::warning('mks fulltext failed, fallback to LIKE', ['error' => $e->getMessage()]);
                $text = [];
            }
        }
        $likeRows = (clone $base)->where(function ($w) use ($terms) {
            foreach ($terms as $orig) {
                $l = '%'.Text::like(trim($orig)).'%';
                $w->orWhere('d.title', 'like', $l)->orWhere('d.subtitle', 'like', $l)->orWhere('d.tags', 'like', $l)->orWhere('d.partner_name', 'like', $l)
                    ->orWhere('d.category_path', 'like', $l);
                DB::getDriverName() === 'mysql' || $w->orWhere('d.body', 'like', $l);
            }
        })->limit(self::MAX_CANDIDATES)->get(['d.product_id', 'd.title', 'd.subtitle', 'd.tags', 'd.partner_name', 'd.category_path', 'd.body']);
        foreach ($likeRows as $d) {
            $s = 0.0;
            foreach ($terms as $orig) {
                $o = mb_strtolower(trim($orig));
                $s += (str_contains(mb_strtolower((string) $d->title), $o) ? 3 : 0) + (str_contains(mb_strtolower((string) $d->subtitle), $o) ? 2 : 0)
                    + (str_contains(mb_strtolower((string) $d->tags), $o) ? 2 : 0) + (str_contains(mb_strtolower((string) $d->category_path), $o) ? 1.5 : 0)
                    + (str_contains(mb_strtolower((string) $d->partner_name), $o) ? 1 : 0) + (str_contains(mb_strtolower((string) $d->body), $o) ? 1 : 0);
            }
            $text[(int) $d->product_id] = max($text[(int) $d->product_id] ?? 0, $s);
        }
        $max = $text === [] ? 0 : max($text);
        foreach ($text as $pid => $s) {
            if ($max > 0) {
                $rel[$pid] = min(1.0, max($rel[$pid] ?? 0, $s / $max) + (isset($rel[$pid]) ? 0.2 : 0));
            }
        }
        if (count($rel) > self::MAX_CANDIDATES) {
            arsort($rel);
            $rel = array_slice($rel, 0, self::MAX_CANDIDATES, true);
        }

        return [$rel, $hits];
    }

    /**
     * 付费推广（MS2 实现 PromotedListings；未绑定时 Null 实现返回空）：页内最多 3 个，加权封顶 15%。
     *
     * @param  array<int, array>  $slice
     * @return array<int, float> product_id => boost
     */
    public function promote(array $slice, string $placement): array
    {
        if ($slice === []) {
            return [];
        }
        try {
            $b = app(PromotedListings::class)->boosts(array_keys($slice), $placement);
        } catch (Throwable $e) {
            Log::warning('promoted listings failed', ['error' => $e->getMessage()]);

            return [];
        }
        $out = [];
        foreach ($b as $pid => $boost) {
            if (isset($slice[(int) $pid]) && is_numeric($boost) && (float) $boost > 0) {
                $out[(int) $pid] = min(DiscoverySettings::PROMOTED_MAX_BOOST, (float) $boost);
            }
        }
        arsort($out);

        return array_slice($out, 0, DiscoverySettings::PROMOTED_PER_PAGE, true);
    }

    /** 搜索词统计：一天一词一行；企业只存哈希用于去重计数，不出接口 */
    private function record(string $q, int $total, int $companyId): void
    {
        $n = Text::norm($q);
        if ($n === '') {
            return;
        }
        try {
            $day = Clock::today();
            $row = DB::table('mks_query_stats')->where('day', $day)->where('norm_term', $n)->first();
            if ($row === null) {
                try {
                    DB::table('mks_query_stats')->insert(['day' => $day, 'norm_term' => $n, 'term' => mb_substr($q, 0, 64), 'created_at' => now(), 'updated_at' => now()]);
                } catch (Throwable) {
                    // 并发下另一请求先插入了，继续累加
                }
                $row = DB::table('mks_query_stats')->where('day', $day)->where('norm_term', $n)->first();
            }
            $hashes = Clock::decode($row->company_hashes);
            $h = substr(sha1('mks:'.$companyId), 0, 10);
            $newCompany = $companyId > 0 && ! in_array($h, $hashes, true) && count($hashes) < 1000;
            $newCompany && $hashes[] = $h;
            DB::table('mks_query_stats')->where('id', $row->id)->update([
                'searches' => DB::raw('searches + 1'), 'zero_count' => DB::raw('zero_count + '.($total === 0 ? 1 : 0)), 'low_count' => DB::raw('low_count + '.($total > 0 && $total < 3 ? 1 : 0)),
                'companies' => DB::raw('companies + '.($newCompany ? 1 : 0)), 'company_hashes' => $newCompany ? Clock::json($hashes) : $row->company_hashes, 'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('mks query stats failed', ['error' => $e->getMessage()]);
        }
    }
}
