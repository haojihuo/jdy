<?php

namespace App\Modules\Govern\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Support\Types;
use App\Modules\Core\Services\PartnerClient;
use App\Modules\Listing\Services\Materials;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** 平台「商品管理」列表、筛选、计数、伙伴下拉、每行能做什么（契约 61 §4.1）。只读 */
final class ProductBoard
{
    public const MATERIAL_MAX = 2000;

    private const REVIEW = ['none', 'reviewing', 'rejected', 'release_failed'];

    private const VERSION = ['none', 'pending_release', 'current_recalled'];

    private const ISSUES = ['after_sale', 'case', 'price', 'material'];

    private const SORT = ['updated', 'listed', 'price', 'installs', 'orders', 'gmv'];

    /** 伙伴服务刚连不上：这一次请求里不再逐个去等 */
    private static bool $partnerDown = false;

    public function __construct(private readonly ProductRequests $requests, private readonly Emergency $emergency) {}

    // ───────────── 列表 ─────────────

    public function list(Request $r): array
    {
        $per = $this->int($r, 'per_page', 1) ?? 20;
        $page = $this->int($r, 'page', 1) ?? 1;
        if ($per > 100) {
            throw $this->bad('per_page', '每页最多 100 条');
        }
        $q = $this->filtered($r);
        if (in_array('material', $this->csv($r, 'issues'), true)) {
            $rows = (clone $q)->limit(self::MATERIAL_MAX + 1)->get(['p.id', 'p.title', 'p.subtitle', 'p.description', 'p.back_category_id', 'p.media', 'p.product_type']);
            if ($rows->count() > self::MATERIAL_MAX) {
                throw $this->bad('issues', '符合条件的商品太多，请先加一个条件');
            }
            $q->whereIn('p.id', array_keys(Materials::missing($rows)) ?: [0]);
        }
        $total = (clone $q)->count();
        $this->sort($q, (string) $r->query('sort', 'updated'));
        $rows = $q->forPage($page, $per)->get(['p.*']);

        return ['items' => $this->rows($rows->all()), 'total' => $total, 'page' => $page, 'per_page' => $per];
    }

    /** 顶部计数：忽略筛选，只排除已删除 */
    public function facets(): array
    {
        $base = fn (): Builder => DB::table('mkt_products as p')->whereNull('p.deleted_at');
        $by = $base()->selectRaw("count(*) as n, sum(case when p.status = 'ON_SALE' then 1 else 0 end) as on_sale, sum(case when p.status = 'DRAFT' then 1 else 0 end) as draft, sum(case when p.owner_partner_id = 0 then 1 else 0 end) as platform")->first();
        $rows = $base()->orderByDesc('p.id')->limit(self::MATERIAL_MAX + 1)->get(['p.id', 'p.title', 'p.subtitle', 'p.description', 'p.back_category_id', 'p.media', 'p.product_type']);

        return ['all' => (int) $by->n, 'on_sale' => (int) $by->on_sale, 'draft' => (int) $by->draft, 'platform' => (int) $by->platform, 'partner' => (int) $by->n - (int) $by->platform,
            'reviewing' => $this->reviewing($base())->count(), 'pending' => $this->pending($base())->count(),
            'material' => $rows->count() > self::MATERIAL_MAX ? null : count(Materials::missing($rows)), 'after_sale' => $this->afterSale($base())->count()];
    }

    public function owners(string $kw): array
    {
        $kw = mb_strtolower(trim($kw));
        $cnt = DB::table('mkt_products')->where('owner_partner_id', '>', 0)->whereNull('deleted_at')->groupBy('owner_partner_id')->selectRaw('owner_partner_id as id, count(*) as c')->orderByDesc('c')->orderBy('id')->limit(1000)->get();
        $out = [];
        foreach ($cnt as $c) {
            $o = self::owner((int) $c->id);
            if ($kw === '' || str_contains(mb_strtolower($o['name']), $kw) || (string) $o['id'] === $kw) {
                $out[] = ['id' => $o['id'], 'name' => $o['name'], 'products' => (int) $c->c];
            }
            if (count($out) >= 50) {
                break;
            }
        }

        return $out;
    }

    // ───────────── 筛选 ─────────────

    private function filtered(Request $r): Builder
    {
        $q = DB::table('mkt_products as p');
        $this->flag($r, 'deleted') ? $q->whereNotNull('p.deleted_at') : $q->whereNull('p.deleted_at');

        $kw = trim(is_string($r->query('q')) ? $r->query('q') : '');
        if ($kw !== '') {
            $q->where(function ($w) use ($kw) {
                self::whereLike($w, 'p.title', $kw);
                self::whereLike($w, 'p.code', $kw, 'or');
                ctype_digit($kw) && strlen($kw) < 19 && $w->orWhere('p.id', (int) $kw);
            });
        }
        match ($this->one($r, 'owner', ['platform', 'partner'])) {
            'platform' => $q->where('p.owner_partner_id', 0), 'partner' => $q->where('p.owner_partner_id', '>', 0), default => null,
        };
        foreach (['types' => ['p.product_type', Types::PRODUCT_TYPES], 'statuses' => ['p.status', array_keys(Actions::STATUS)]] as $k => [$col, $ok]) {
            ($v = $this->csv($r, $k, $ok)) !== [] && $q->whereIn($col, $v);
        }
        ($v = $this->ids($r, 'owner_ids')) !== [] && $q->whereIn('p.owner_partner_id', $v);
        ($v = $this->ids($r, 'category_ids')) !== [] && $q->where(fn ($w) => $w->whereIn('p.back_category_id', $v)
            ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('mkt_product_categories as c')->whereColumn('c.product_id', 'p.id')->whereIn('c.category_id', $v)));
        ($v = $this->ids($r, 'tag_ids')) !== [] && $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkt_product_tags as t')->whereColumn('t.product_id', 'p.id')->whereIn('t.tag_id', $v));
        ($v = $this->csv($r, 'pricing_modes', Types::PRICING_MODES)) !== [] && $q->whereExists(fn ($s) => $this->publicSkus($s->selectRaw('1'))->whereIn('s.pricing_mode', $v));

        match ($this->one($r, 'review', self::REVIEW)) {
            'none' => $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('mkl_reviews as v')->whereColumn('v.product_id', 'p.id')),
            'reviewing' => $this->reviewing($q),
            'rejected' => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkl_reviews as v')->whereColumn('v.product_id', 'p.id')->where('v.status', 'REJECTED')
                ->whereNotExists(fn ($n) => $n->selectRaw('1')->from('mkl_reviews as v2')->whereColumn('v2.product_id', 'v.product_id')->whereColumn('v2.id', '>', 'v.id'))),
            'release_failed' => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkl_reviews as v')->whereColumn('v.product_id', 'p.id')->where('v.open_key', 1)->where('v.status', 'SIGN_FAILED')),
            default => null,
        };
        match ($this->one($r, 'version', self::VERSION)) {
            'none' => $q->whereNull('p.current_version_id')->whereNotIn('p.product_type', Actions::PACKAGELESS),
            'pending_release' => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkt_product_versions as pv')->whereColumn('pv.product_id', 'p.id')
                ->whereIn('pv.review_status', ['PACKAGING', 'MACHINE_REVIEW', 'SMOKE_INSTALL', 'UPGRADE_DRILL', 'MANUAL_REVIEW', 'APPROVED'])),
            // 召回当前版本后，要么换成旧版本（不算），要么没有当前版本；老数据里当前版本可能还指着已召回的
            'current_recalled' => $q->where(fn ($w) => $w->whereExists(fn ($s) => $s->selectRaw('1')->from('mkt_product_versions as pv')->whereColumn('pv.id', 'p.current_version_id')->where('pv.review_status', 'YANKED'))
                ->orWhere(fn ($x) => $x->whereNull('p.current_version_id')->whereExists(fn ($s) => $s->selectRaw('1')->from('mkt_product_versions as pv')->whereColumn('pv.product_id', 'p.id')->where('pv.review_status', 'YANKED')))),
            default => null,
        };

        $free = $r->query('free');
        if ($free !== null && $free !== '') {
            // null（没有标价、只有询价）不是免费，也不算「收费」
            $this->flag($r, 'free') ? $q->where($this->price(), '=', 0) : $q->where($this->price(), '>', 0);
        }
        ($v = $this->int($r, 'price_min')) !== null && $q->where($this->price(), '>=', $v);
        ($v = $this->int($r, 'price_max')) !== null && $q->where($this->price(), '<=', $v);
        ($v = $this->int($r, 'installs_min')) !== null && $q->where($this->installs(), '>=', $v);
        ($v = $this->int($r, 'orders_min')) !== null && $q->where($this->orders('count(distinct l.order_id)'), '>=', $v);
        ($v = $this->int($r, 'gmv_min')) !== null && $q->where($this->gmv(), '>=', $v);
        $min = $r->query('rating_min');
        if ($min !== null && $min !== '') {
            if (! is_numeric($min) || $min < 0 || $min > 5) {
                throw $this->bad('rating_min', '评分要在 0～5 之间');
            }
            $q->where(fn ($s) => $s->from('mks_reviews as rv')->whereColumn('rv.product_id', 'p.id')->where('rv.status', 'PUBLISHED')->selectRaw('avg(rv.stars)'), '>=', (float) $min);
        }
        foreach ($this->csv($r, 'issues', self::ISSUES) as $i) {
            match ($i) {
                'after_sale' => $this->afterSale($q),
                'case' => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkl_cases as c')->whereColumn('c.product_id', 'p.id')),
                'price' => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkp_adjust_states as a')->whereColumn('a.product_id', 'p.id')),
                default => null, // material 在 list() 里判
            };
        }
        $this->flag($r, 'pending') && $this->pending($q);
        foreach (['listed' => 'p.first_listed_at', 'updated' => 'p.updated_at'] as $k => $col) {
            ($d = $this->date($r, $k.'_from')) !== null && $q->where($col, '>=', $d.' 00:00:00');
            ($d = $this->date($r, $k.'_to')) !== null && $q->where($col, '<=', $d.' 23:59:59');
        }

        return $q;
    }

    private function reviewing(Builder $q): Builder
    {
        return $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkl_reviews as v')->whereColumn('v.product_id', 'p.id')->where('v.open_key', 1)->whereIn('v.status', ['RUNNING', 'MANUAL', 'SIGNING']));
    }

    private function pending(Builder $q): Builder
    {
        return $q->whereExists(fn ($s) => $s->selectRaw('1')->from('mkt_dual_reviews as d')->whereColumn('d.product_id', 'p.id')->where('d.status', 'PENDING')->where('d.expires_at', '>', Clock::ts()));
    }

    private function afterSale(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->whereExists(fn ($s) => $s->selectRaw('1')->from('mkt_order_lines as l')->whereColumn('l.product_id', 'p.id')->where('l.aftersale_open', true))
            ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('mkt_order_lines as l')->whereColumn('l.bundle_product_id', 'p.id')->where('l.aftersale_open', true)));
    }

    /** 与 Catalog::publicPrices 逐条一致：在用、不是专属、没过期、不是询价，取最低 */
    private function price(): \Closure
    {
        return fn ($s) => $this->publicSkus($s->selectRaw('min(s.list_price_cents)'))->where('s.pricing_mode', '<>', 'QUOTE');
    }

    private function publicSkus(Builder $s): Builder
    {
        return $s->from('mkt_skus as s')->whereColumn('s.product_id', 'p.id')->where('s.status', 'ACTIVE')->whereNull('s.private_company_id')
            ->where(fn ($w) => $w->whereNull('s.expires_at')->orWhere('s.expires_at', '>', Clock::ts()));
    }

    private function installs(): \Closure
    {
        return fn ($s) => $s->from('lic_installations as i')->whereColumn('i.product_id', 'p.id')->whereIn('i.state', ['ACTIVE', 'PARTIAL'])->selectRaw('count(distinct i.company_id)');
    }

    private function orders(string $select): \Closure
    {
        return fn ($s) => $s->from('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->whereNotNull('o.paid_at')
            ->where(fn ($w) => $w->whereColumn('l.product_id', 'p.id')->orWhereColumn('l.bundle_product_id', 'p.id'))->selectRaw($select);
    }

    private function gmv(): \Closure
    {
        return $this->orders('coalesce(sum(l.pay_cents), 0) - coalesce(sum(l.refunded_cents), 0)');
    }

    private function sort(Builder $q, string $raw): void
    {
        [$k, $dir] = array_pad(explode(':', $raw, 2), 2, 'desc');
        if (! in_array($k, self::SORT, true) || ! in_array($dir, ['asc', 'desc'], true)) {
            throw $this->bad('sort', '排序方式不对');
        }
        if ($k === 'updated') {
            $q->orderBy('p.updated_at', $dir);
        } else {
            $expr = match ($k) {
                'listed' => 'p.first_listed_at', 'price' => $this->price(), 'installs' => $this->installs(), 'orders' => $this->orders('count(distinct l.order_id)'), 'gmv' => $this->gmv(),
            };
            if ($k === 'listed' || $k === 'price') { // 没有值的不管升降序都排最后
                $q->orderByRaw('case when ('.($k === 'listed' ? 'p.first_listed_at' : $this->sql($q, $expr, $b)).') is null then 1 else 0 end', $k === 'listed' ? [] : $b);
            }
            $q->orderBy($expr, $dir);
        }
        $q->orderByDesc('p.id');
    }

    private function sql(Builder $q, \Closure $expr, ?array &$bindings): string
    {
        $s = $q->newQuery();
        $expr($s);
        $bindings = $s->getBindings();

        return $s->toSql();
    }

    // ───────────── 行 ─────────────

    /** @param list<object> $ps @return list<array> */
    public function rows(array $ps): array
    {
        $ids = array_map(static fn ($p) => (int) $p->id, $ps);
        if ($ids === []) {
            return [];
        }
        $prices = Catalog::publicPrices($ids);
        $vers = DB::table('mkt_product_versions')->whereIn('id', array_filter(array_map(static fn ($p) => $p->current_version_id, $ps)))->get(['id', 'version', 'review_status'])->keyBy('id');
        $inst = DB::table('lic_installations')->whereIn('product_id', $ids)->whereIn('state', ['ACTIVE', 'PARTIAL'])->groupBy('product_id')->selectRaw('product_id, count(distinct company_id) as c')->pluck('c', 'product_id');
        [$orders, $gmv] = $this->sales($ids);
        $rate = DB::table('mks_reviews')->whereIn('product_id', $ids)->where('status', 'PUBLISHED')->groupBy('product_id')->selectRaw('product_id, count(*) as c, avg(stars) as a')->get()->keyBy('product_id');
        $holds = DB::table('mkt_product_holds')->whereIn('product_id', $ids)->where('status', 'ACTIVE')->get()->groupBy('product_id');
        $pend = DB::table('mkt_dual_reviews')->whereIn('product_id', $ids)->where('status', 'PENDING')->where('expires_at', '>', Clock::ts())->get()->keyBy('product_id');
        $rev = DB::table('mkl_reviews')->whereIn('product_id', $ids)->where('open_key', 1)->pluck('status', 'product_id');
        $as = $this->afterSale(DB::table('mkt_products as p')->whereIn('p.id', $ids))->pluck('p.id')->flip();
        $case = DB::table('mkl_cases')->whereIn('product_id', $ids)->distinct()->pluck('product_id')->flip();
        $bad = DB::table('mkp_adjust_states')->whereIn('product_id', $ids)->pluck('product_id')->flip();
        $miss = Materials::missing($ps);
        $used = $this->emergency->used($ids);

        return array_map(function ($p) use ($prices, $vers, $inst, $orders, $gmv, $rate, $holds, $pend, $rev, $as, $case, $bad, $miss, $used) {
            $id = (int) $p->id;
            $hs = ($holds[$id] ?? collect())->keyBy('kind')->all();
            $h = ProductHolds::primary($hs);
            $o = $pend[$id] ?? null;
            $v = $p->current_version_id !== null ? ($vers[$p->current_version_id] ?? null) : null;
            $flags = array_keys(array_filter(['reviewing' => in_array($rev[$id] ?? null, ['RUNNING', 'MANUAL', 'SIGNING'], true), 'release_failed' => ($rev[$id] ?? null) === 'SIGN_FAILED', 'after_sale' => isset($as[$id]),
                'case' => isset($case[$id]), 'price' => isset($bad[$id]), 'material' => isset($miss[$id]), 'recalled' => $v?->review_status === 'YANKED', 'no_version' => $v === null && ! in_array($p->product_type, Actions::PACKAGELESS, true)]));

            return ['id' => $id, 'code' => $p->code, 'title' => $p->title, 'icon' => $p->icon, 'product_type' => $p->product_type, 'bundle_kind' => $p->bundle_kind, 'owner' => self::owner((int) $p->owner_partner_id),
                'status' => $p->status, 'status_text' => Actions::status($p->status), 'deleted_at' => $p->deleted_at, 'delete_reason' => $p->delete_reason, 'price_cents' => $prices[$id]['price_cents'], 'pricing_modes' => $prices[$id]['modes'],
                'version' => $v?->version, 'installs' => (int) ($inst[$id] ?? 0), 'orders' => $orders[$id] ?? 0, 'gmv_cents' => $gmv[$id] ?? 0,
                'rating' => isset($rate[$id]) ? round((float) $rate[$id]->a, 1) : null, 'rating_count' => (int) ($rate[$id]->c ?? 0), 'flags' => $flags, 'material' => $miss[$id] ?? null,
                'hold' => $h !== null ? ['kind' => $h->kind, 'kind_text' => ProductHolds::KIND_TEXT[$h->kind], 'until_at' => $h->until_at, 'appeal_due_at' => $h->appeal_due_at, 'delete_due_at' => $h->delete_due_at] : null,
                'pending' => $o !== null ? $this->requests->brief($o) : null, 'on_sale_from' => $p->on_sale_from, 'on_sale_to' => $p->on_sale_to, 'updated_at' => (string) $p->updated_at, 'first_listed_at' => $p->first_listed_at,
                'actions' => $this->actions($p, $hs, $o, isset($used[$id]))];
        }, $ps);
    }

    /** 一条订单行同时算在子商品和它所属的组合头上；同一个商品只算一次 @param list<int> $ids @return array{0: array<int, int>, 1: array<int, int>} */
    private function sales(array $ids): array
    {
        $n = $m = [];
        foreach (DB::table('mkt_products as p')->whereIn('p.id', $ids)->select('p.id')->selectSub($this->orders('count(distinct l.order_id)'), 'n')->selectSub($this->gmv(), 'm')->get() as $x) {
            $n[(int) $x->id] = (int) $x->n;
            $m[(int) $x->id] = (int) $x->m;
        }

        return [$n, $m];
    }

    /**
     * 每行的按钮。平台自己的商品直接做，伙伴的商品一律发起申请（mode = request）。页面不自己判断。
     *
     * @param  array<string, object>  $holds
     * @return list<array{key: string, enabled: bool, mode: string, why: ?string}>
     */
    public function actions(object $p, array $holds, ?object $open, bool $emergencyUsed): array
    {
        $out = [];
        $add = static function (string $key, string $mode, ?string $why) use (&$out): void {
            $out[] = ['key' => $key, 'enabled' => $why === null, 'mode' => $mode, 'why' => $why];
        };
        $st = (string) $p->status;
        $txt = '商品现在是「'.Actions::status($st).'」';
        $gone = $p->deleted_at !== null ? '商品已删除，请先找回' : null;
        $hasV = DB::table('mkt_product_versions')->where('product_id', $p->id)->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->exists();
        $wait = $open !== null ? '已有一张待审批的单，请先处理它' : null;
        if ((int) $p->owner_partner_id === 0) {
            $add('list', 'direct', $gone ?? (! in_array($st, ['APPROVED', 'PAUSED', 'OFF_SHELF'], true) ? $txt.'，不能上架' : ($holds !== [] ? '平台已限制销售' : SaleCheck::blocker($p))));
            $add('off_shelf', 'direct', $gone ?? (in_array($st, ['ON_SALE', 'PAUSED'], true) ? null : $txt));
            $add('pause', 'direct', $gone ?? ($st === 'ON_SALE' ? null : $txt));
            $add('delete', 'direct', $p->deleted_at !== null ? '商品已删除' : (in_array($st, ['ON_SALE', 'PAUSED'], true) ? ProductDeletion::OFF_SHELF_FIRST : null));
            $add('restore', 'direct', $p->deleted_at !== null ? null : '商品没有删除');
            $add('submit', 'direct', $gone ?? (in_array($st, ['DRAFT', 'REJECTED'], true) ? null : $txt));
            $add('edit', 'direct', $gone);
        } else {
            foreach (['list' => Actions::RELIST, 'off_shelf' => Actions::OFF_SHELF, 'pause' => Actions::PAUSE, 'delete' => Actions::FORCE_DELETE, 'restore' => Actions::RESTORE] as $k => $a) {
                $add($k, 'request', $wait ?? ProductRequests::whyNot($p, $a, $holds));
            }
            $add('submit', 'request', '伙伴的商品由伙伴自己提交审核');
            $add('edit', 'request', '伙伴的商品只能由伙伴自己改，可以给伙伴发通知');
            $add('emergency_pause', 'direct', Emergency::whyNot($p, $emergencyUsed)?->getMessage());
            $add('notify_partner', 'direct', null);
        }
        $add('recall', 'request', $wait ?? ($hasV ? null : '没有已发布的版本'));

        return $out;
    }

    // ───────────── 公共小工具 ─────────────

    /** @return array{id: int, name: string, is_platform: bool} */
    public static function owner(int $subjectId): array
    {
        if ($subjectId <= 0) {
            return ['id' => 0, 'name' => '平台官方', 'is_platform' => true];
        }
        $name = Cache::get('mks:pname:'.$subjectId); // 和市场列表同一份缓存（SearchIndex::partnerName）
        if (! is_string($name) || $name === '') {
            $name = '';
            if (! self::$partnerDown) {
                try {
                    $name = (string) (app(PartnerClient::class)->get('/market/pricing-context?subject_id='.$subjectId)['name'] ?? '');
                    $name !== '' && Cache::put('mks:pname:'.$subjectId, $name, 3600);
                } catch (MarketException $e) {
                    self::$partnerDown = $e->status >= 500 && $e->status !== 501;
                } catch (Throwable) {
                    self::$partnerDown = true;
                }
            }
            $name !== '' || $name = (string) (DB::table('mks_search_docs')->where('owner_partner_id', $subjectId)->whereNotNull('partner_name')->value('partner_name') ?? '');
        }

        return ['id' => $subjectId, 'name' => $name !== '' ? $name : '伙伴 #'.$subjectId, 'is_platform' => false];
    }

    public static function forget(): void
    {
        self::$partnerDown = false;
    }

    /** 部分匹配；% 和 _ 按普通字符处理（自己指定转义符，sqlite 和 MySQL 一样） */
    public static function whereLike(Builder $q, string $col, string $kw, string $bool = 'and'): Builder
    {
        return $q->whereRaw($col." like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $kw).'%'], $bool);
    }

    private function bad(string $k, string $msg): MarketException
    {
        return MarketException::validation([$k => [$msg]], $msg);
    }

    /** @param list<string>|null $allowed @return list<string> */
    private function csv(Request $r, string $k, ?array $allowed = null): array
    {
        $raw = $r->query($k);
        if ($raw === null || $raw === '') {
            return [];
        }
        $v = is_string($raw) ? array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn ($x) => $x !== ''))) : null;
        if ($v === null || count($v) > 200 || ($allowed !== null && array_diff($v, $allowed) !== [])) {
            throw $this->bad($k, '筛选条件「'.$k.'」的值不对');
        }

        return $v;
    }

    /** @return list<int> */
    private function ids(Request $r, string $k): array
    {
        return array_map(function ($x) use ($k) {
            return ctype_digit($x) && strlen($x) < 19 ? (int) $x : throw $this->bad($k, '筛选条件「'.$k.'」的值不对');
        }, $this->csv($r, $k));
    }

    private function one(Request $r, string $k, array $allowed): ?string
    {
        $v = $r->query($k);
        if ($v === null || $v === '') {
            return null;
        }

        return is_string($v) && in_array($v, $allowed, true) ? $v : throw $this->bad($k, '筛选条件「'.$k.'」的值不对');
    }

    private function flag(Request $r, string $k): bool
    {
        return $this->one($r, $k, ['0', '1']) === '1';
    }

    private function int(Request $r, string $k, int $min = 0): ?int
    {
        $v = $r->query($k);
        if ($v === null || $v === '') {
            return null;
        }

        return is_string($v) && ctype_digit($v) && strlen($v) < 16 && (int) $v >= $min ? (int) $v : throw $this->bad($k, '「'.$k.'」要填不小于 '.$min.' 的整数');
    }

    private function date(Request $r, string $k): ?string
    {
        $v = $r->query($k);
        if ($v === null || $v === '') {
            return null;
        }
        $ok = is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

        return $ok ? $v : throw $this->bad($k, '日期要写成 2026-12-24 这样');
    }
}
