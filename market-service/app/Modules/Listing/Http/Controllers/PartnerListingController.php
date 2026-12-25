<?php

namespace App\Modules\Listing\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Govern\Services\Appeals;
use App\Modules\Govern\Services\GovernSwitch;
use App\Modules\Listing\Services\Listings;
use App\Modules\Listing\Services\PartnerWorks;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Modules\Listing\Services\SellerGate;
use App\Modules\Listing\Services\Whitelist;
use App\Modules\Listing\Support\Fingerprint;
use App\Support\Api;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴中心「作品与上架」「商品管理」（M2 §7.1）：/api/v1/market/partner/{sources, works, products, builds, versions, bundles}/**
 * 团队角色（M2 §1.3）：写 = owner / partner_admin / product_ops；engineer 只读。伙伴身份只由可信头推导，商品对不上主人一律 404。
 * 每个写操作先过 SellerGate 四道闸门（action 粒度：create / edit / submit / publish / maintain）。
 */
final class PartnerListingController extends Controller
{
    private const WRITE = ['owner', 'partner_admin', 'product_ops'];

    private const READ = ['owner', 'partner_admin', 'product_ops', 'engineer'];

    public function __construct(private readonly Listings $listings, private readonly SellerGate $gate, private readonly PartnerWorks $works, private readonly ReviewPipeline $pipeline) {}

    /**
     * MKI 集成：伙伴市场概况（MF2 各页共用）——白名单、闸门原因、配额、上架角色、团队角色（大写编码）、资格条件清单。
     * 只读、任何团队成员可看；数据全部来自 seller-context，不另调 partner。
     */
    public function overview(Request $r, Whitelist $whitelist): JsonResponse
    {
        $s = Ctx::requireSeller($r);
        $sid = (int) $s['subject_id'];
        $white = $sid > 0 ? $whitelist->contains($sid) : true;
        $check = ! empty($s['platform']) ? ['ok' => true] : $this->gate->checkSeller($s, 'APP_SYSTEM', 'submit');
        $quota = (array) ($s['quota'] ?? []);
        $ms = array_values((array) ($s['memberships'] ?? []));
        $soft = array_values(array_filter($ms, fn ($m) => in_array('CAP_LIST_SOFTWARE', (array) ($m['capabilities'] ?? $m['effective_capabilities'] ?? []), true)));
        $active = array_values(array_filter($soft, fn ($m) => ($m['status'] ?? '') === 'ACTIVE' && array_intersect((array) ($m['flags'] ?? []), SellerGate::RESTRICT) === []));
        $level = array_filter($active, fn ($m) => (int) ($m['tier_rank'] ?? 0) >= 2 && ($m['level'] ?? '') !== 'STANDARD');
        $gates = [
            ['key' => 'WHITELIST', 'label' => '在上架白名单（邀请制，K1）', 'passed' => $white, 'detail' => $white ? null : '提交「申请上架资格」或等平台邀请'],
            ['key' => 'CAPABILITY', 'label' => '有软件上架能力', 'passed' => $soft !== [], 'detail' => $soft !== [] ? null : '伙伴身份没有 CAP_LIST_SOFTWARE'],
            ['key' => 'STATUS', 'label' => '伙伴身份有效、无冻结 / 欠款 / 清退标记', 'passed' => $active !== [], 'detail' => null],
            ['key' => 'LEVEL', 'label' => '认证档及以上（K13）', 'passed' => $level !== [], 'detail' => $level !== [] ? null : '标准档只能建草稿，不能提审 / 上架'],
            ['key' => 'DEPOSIT', 'label' => '保证金足额', 'passed' => empty($s['deposit']['shortfall']), 'detail' => null],
        ];

        $features = app(\App\Modules\Core\Services\Features::class);

        return Api::ok([
            'subject_id' => $sid,
            // F3：总开关 MARKET_PARTNER_LISTING_ENABLED 关时，所有写接口 403 FEATURE_DISABLED；前端（商品管理、官网素材工作台）据此提示「平台暂未开放服务商上架」
            'listing_enabled' => $features->on('partner_listing'),
            'whitelisted' => $white,
            'gate_reason' => $check['ok'] ? null : ($check['data']['reason'] ?? $check['code'] ?? null),
            'listings_used' => (int) ($quota['p_market_listings']['used'] ?? 0),
            'listings_limit' => isset($quota['p_market_listings']['limit']) ? (int) $quota['p_market_listings']['limit'] : null,
            'bundles_used' => (int) ($quota['p_market_bundles']['used'] ?? 0),
            'bundles_limit' => isset($quota['p_market_bundles']['limit']) ? (int) $quota['p_market_bundles']['limit'] : null,
            'listing_roles' => array_map(fn ($m) => ['id' => (int) $m['id'], 'name' => (string) ($m['role_type_name'] ?? $m['plan_name'] ?? $m['level'] ?? ('身份 '.$m['id']))], $soft),
            'team_roles' => array_values(array_unique(array_map(fn ($x) => strtoupper((string) $x), (array) ($s['team_roles'] ?? [])))),
            'categories_allowed' => array_map('intval', (array) ($s['categories_allowed'] ?? [])),
            'deposit' => $s['deposit'] ?? null,
            'gates' => $gates,
        ]);
    }

    /** MKI 集成：商品编辑器的可选项——后台类目（有主营类目白名单时只给白名单内的）、前台类目、标签 */
    public function productOptions(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $allowed = array_map('intval', (array) ($s['categories_allowed'] ?? []));
        $cats = DB::table('mkt_categories')->where('status', 'ACTIVE')->orderBy('sort')->orderBy('id')->get(['id', 'parent_id', 'kind', 'code', 'name']);
        $back = $cats->where('kind', 'BACK')->filter(fn ($c) => $allowed === [] || in_array((int) $c->id, $allowed, true));
        $shape = fn ($c) => ['id' => (int) $c->id, 'parent_id' => $c->parent_id !== null ? (int) $c->parent_id : null, 'code' => $c->code, 'name' => $c->name];

        return Api::ok(['categories' => $back->map($shape)->values()->all(), 'front_categories' => $cats->where('kind', 'FRONT')->map($shape)->values()->all(),
            'tags' => DB::table('mkt_tags')->orderBy('kind')->orderBy('sort')->get(['id', 'kind', 'name'])->map(fn ($t) => ['id' => (int) $t->id, 'kind' => $t->kind, 'name' => $t->name])->all()]);
    }

    public function sources(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);

        return Api::ok(['source_types' => Listings::SOURCE_TYPES, 'works' => $this->works->list((int) $s['subject_id'])]);
    }

    public function works(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);

        return Api::ok(['items' => $this->works->list((int) $s['subject_id'])]);
    }

    public function work(Request $r, int $id): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);

        return Api::ok($this->works->show($id, (int) $s['subject_id']));
    }

    /** 委托作品「另存为作品」（P5 §8） */
    public function createWork(Request $r): JsonResponse
    {
        $s = $this->writer($r, 'APP_SYSTEM', 'edit');
        $b = $r->validate(['source_delegation_id' => 'required|integer|min:1', 'title' => 'nullable|string|max:128']);

        return Api::ok($this->works->create((int) $s['subject_id'], $b));
    }

    public function requestConsent(Request $r, int $id): JsonResponse
    {
        $s = $this->writer($r, 'APP_SYSTEM', 'edit');

        return Api::ok($this->works->requestConsent($id, (int) $s['subject_id']));
    }

    public function products(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $q = DB::table('mkt_products')->where('owner_partner_id', (int) $s['subject_id'])->orderByDesc('id');
        foreach (['status', 'product_type', 'price_status'] as $k) {
            $r->filled($k) && $q->where($k, $r->query($k));
        }
        $r->filled('keyword') && $q->where('title', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $r->query('keyword')).'%');

        $r->filled('bundle_kind') && $q->where('bundle_kind', $r->query('bundle_kind'));
        // deleted=1 只看已删除，0 只看没删除的；不传照旧全给（旧页面）
        if ($r->filled('deleted')) {
            (int) $r->validate(['deleted' => 'in:0,1'])['deleted'] === 1 ? $q->whereNotNull('deleted_at') : $q->whereNull('deleted_at');
        }

        // MKI 集成：作品库按商品展示，带来源与最近一次打包（MF2 market-works）
        $page = Api::page($q, $r, function ($p) {
            $b = DB::table('mkl_builds')->where('product_id', $p->id)->orderByDesc('id')->first(['id', 'status', 'version_id']);
            $v = $b && $b->version_id ? DB::table('mkt_product_versions')->where('id', $b->version_id)->value('version') : null;

            return ['id' => (int) $p->id, 'code' => $p->code, 'title' => $p->title, 'subtitle' => $p->subtitle, 'product_type' => $p->product_type, 'template_subtype' => $p->template_subtype,
                'bundle_kind' => $p->bundle_kind, 'status' => $p->status, 'price_status' => $p->price_status, 'sales_count' => (int) $p->sales_count, 'current_version_id' => $p->current_version_id,
                'source_type' => $p->source_type, 'source_ref' => $p->source_ref, 'ip_consent_ref' => $p->ip_consent_ref, 'allow_curated' => (bool) $p->allow_curated, 'allow_joint' => (bool) $p->allow_joint,
                'last_build_id' => $b ? (int) $b->id : null, 'last_build_status' => $b->status ?? null, 'last_version' => $v,
                'on_sale_from' => $p->on_sale_from, 'on_sale_to' => $p->on_sale_to, 'updated_at' => (string) $p->updated_at, 'deleted_at' => $p->deleted_at];
        });
        $holds = Appeals::forPartner(array_column($page['items'], 'id'));
        $page['items'] = array_map(static fn ($x) => $x + ['hold' => $holds[$x['id']] ?? null], $page['items']);

        return Api::ok($page);
    }

    public function product(Request $r, int $id): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $this->listings->owned($id, $s);

        return Api::ok($this->listings->detail($id) + ['hold' => Appeals::forPartner([$id])[$id] ?? null]);
    }

    public function createProduct(Request $r): JsonResponse
    {
        $b = $r->validate(['product_type' => 'required|string|in:APP_SYSTEM,TEMPLATE,AI_TOOL,BUNDLE,SERVICE,ADDON', 'title' => 'required|string|max:128']);
        $s = $this->writer($r, $b['product_type'], 'create');

        return Api::ok($this->listings->create($r->except(['owner_partner_id', 'owner_company_id', 'status']), $s, Ctx::userId($r)));
    }

    public function updateProduct(Request $r, int $id): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'edit');

        return Api::ok($this->listings->update($id, $r->all(), $s));
    }

    public function saveSku(Request $r, int $id, ?int $skuId = null): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'edit');
        $r->validate(['list_price_cents' => 'nullable|integer|min:0|max:100000000000', 'pricing_mode' => 'nullable|string|max:16']);

        return Api::ok($this->listings->saveSku($id, $r->all(), $s, Ctx::userId($r), $skuId));
    }

    public function bundleItems(Request $r, int $id): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'edit');
        $b = $r->validate(['items' => 'required|array|min:2|max:8', 'items.*.child_product_id' => 'required|integer', 'items.*.child_sku_id' => 'required|integer']);

        return Api::ok($this->listings->saveBundleItems($id, $r->input('items'), $s));
    }

    /** 一步建组合：{title, bundle_kind, items[], price_cents, ...资料} */
    public function createBundle(Request $r): JsonResponse
    {
        $b = $r->validate(['title' => 'required|string|max:128', 'bundle_kind' => 'required|in:SAME_OWNER,ADD_ON,JOINT,SOLUTION', 'items' => 'required|array|min:2|max:8',
            'items.*.child_product_id' => 'required|integer', 'items.*.child_sku_id' => 'nullable|integer', 'price_cents' => 'required|integer|min:0']);
        $s = $this->writer($r, 'BUNDLE', 'create');
        // MKI 集成：联合组合里别家的子项伙伴拿不到 SKU 列表——不给 child_sku_id 时取该商品第一个公开在售规格
        foreach ($b['items'] as $i => $it) {
            if (empty($it['child_sku_id'])) {
                $sku = DB::table('mkt_skus')->where('product_id', (int) $it['child_product_id'])->whereNull('private_company_id')->where('status', 'ACTIVE')->orderBy('id')->value('id');
                $b['items'][$i]['child_sku_id'] = $sku ?? throw MarketException::validation(["items.$i.child_sku_id" => ['子商品没有可售规格']]);
            }
        }

        return Api::ok(DB::transaction(function () use ($r, $b, $s) {
            $p = $this->listings->create(['product_type' => 'BUNDLE'] + $r->except(['items', 'price_cents', 'owner_partner_id', 'status']), $s, Ctx::userId($r));
            $this->listings->saveBundleItems((int) $p['id'], $b['items'], $s);

            return $this->listings->saveSku((int) $p['id'], ['name' => '组合', 'pricing_mode' => 'ONE_TIME', 'list_price_cents' => (int) $b['price_cents']], $s, Ctx::userId($r));
        }));
    }

    public function build(Request $r, int $id): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'edit');
        $r->validate(['version' => 'required|string|max:32', 'system_ids' => 'nullable|array', 'changelog' => 'nullable|string|max:5000']);
        $in = $r->all();
        // MKI 集成：自有系统作品建商品时 source_ref = 系统 id，打包不再要求前端重复传 system_id
        $p = $this->listings->owned($id, $s);
        if (empty($in['system_id']) && empty($in['system_ids']) && ($p['source_type'] ?? '') === 'own_system' && ctype_digit((string) ($p['source_ref'] ?? ''))) {
            $in['system_id'] = (int) $p['source_ref'];
        }

        return Api::ok($this->withGateItems($this->listings->build($id, $in, $s, Ctx::userId($r))));
    }

    public function buildShow(Request $r, int $buildId): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $b = $this->listings->buildShape($buildId);
        $this->listings->owned($b['product_id'], $s);

        return Api::ok($this->withGateItems($b));
    }

    public function submit(Request $r, int $id): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'submit');
        $b = $r->validate(['version_id' => 'nullable|integer']);

        return Api::ok($this->listings->submit($id, $b, $s, Ctx::userId($r)));
    }

    public function withdraw(Request $r, int $id): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'maintain');

        return Api::ok($this->pipeline->withdraw((int) $this->listings->owned($id, $s)['id'], Ctx::userId($r)));
    }

    public function publish(Request $r, int $id): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'publish');
        $b = $r->validate(['on_sale_from' => 'nullable|date', 'on_sale_to' => 'nullable|date']);

        return Api::ok($this->listings->publish($id, $b, $s, Ctx::userId($r)));
    }

    public function unpublish(Request $r, int $id): JsonResponse
    {
        $s = $this->writerFor($r, $id, 'maintain');
        // 新页面上线后（开关打开）原因必填；在那之前旧页面不带原因，不能拦
        $need = GovernSwitch::on('use_product_requests');
        $why = trim((string) ($r->validate(['reason' => ($need ? 'required' : 'nullable').'|string|max:200'])['reason'] ?? ''));
        if (($need || $why !== '') && mb_strlen($why) < 2) {
            throw MarketException::validation(['reason' => ['请写明下架原因（2～200 个字）']], '请写明下架原因（2～200 个字）');
        }

        return Api::ok($this->listings->unpublish($id, $s, Ctx::userId($r), $why !== '' ? $why : null));
    }

    public function reviews(Request $r, int $id): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $this->listings->owned($id, $s);
        $ids = DB::table('mkl_reviews')->where('product_id', $id)->orderByDesc('id')->limit(20)->pluck('id');

        return Api::ok(['items' => $ids->map(fn ($x) => $this->forOwner($this->pipeline->shape((int) $x, true)))->all()]);
    }

    /** 版本详情 + 与上一个过审版本的结构差异（伙伴自查：预估小 / 大版本） */
    public function version(Request $r, int $versionId): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $v = DB::table('mkt_product_versions')->where('id', $versionId)->first() ?? throw MarketException::notFound('版本不存在');
        $this->listings->owned((int) $v->product_id, $s);
        $prev = DB::table('mkt_product_versions')->where('product_id', $v->product_id)->where('id', '<>', $v->id)->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('version_no')->first();
        $a = $prev ? Fingerprint::shingles(Clock::decode($prev->inventory_json)) : [];
        $b = Fingerprint::shingles(Clock::decode($v->inventory_json));

        return Api::ok(['id' => (int) $v->id, 'product_id' => (int) $v->product_id, 'version' => $v->version, 'review_status' => $v->review_status, 'package_sha256' => $v->package_sha256,
            'changelog' => $v->changelog, 'manifest' => Clock::decode($v->manifest_json), 'diff' => $prev === null ? null : ['against' => $prev->version, 'added' => array_values(array_diff($b, $a)),
                'removed' => array_values(array_diff($a, $b)), 'diff_score' => round(1 - Fingerprint::jaccard($a, $b), 4)]]);
    }

    /**
     * MKI 集成：build.done 事件只带 G1–G4 的计数；打包报告页要逐条明细（级别、定位、怎么改），完成后向 installer 取构建报告，
     * 拼成 reports{G1:[…],G2:[…],G3:[…],G4:[…],export:[…]}。installer 不可用时只回计数，不报错。
     */
    private function withGateItems(array $b): array
    {
        $b['progress'] = match ($b['status']) {
            'REQUESTED' => 5, 'RUNNING' => 50, default => 100,
        };
        if (! in_array($b['status'], ['DONE', 'BLOCKED', 'FAILED'], true) || empty($b['installer_build_id'])) {
            return $b;
        }
        try {
            $rep = (array) (app(InstallerClient::class)->buildReport((string) $b['installer_build_id'])['report'] ?? []);
        } catch (MarketException) {
            return $b;
        }
        $out = [];
        foreach ((array) ($rep['gates'] ?? []) as $gate => $g) {
            $out[(string) $gate] = array_values(array_filter((array) ($g['items'] ?? []), 'is_array'));
        }
        $export = $rep['export']['items'] ?? $rep['export'] ?? null;
        if (is_array($export) && array_is_list($export)) {
            // G1 已经收了打包时的每一条（位置拼在话的最后），这里只补 G1 里没有的，不然同一处会数两遍
            $key = static fn (array $i, string $at = ''): string => implode("\0", [(string) ($i['code'] ?? ''), (string) ($i['ref'] ?? ''), ($i['msg'] ?? '').$at]);
            $inG1 = array_flip(array_map($key, $out['G1'] ?? []));
            $rest = array_values(array_filter($export, static fn ($i) => is_array($i) && ! isset($inG1[$key($i, empty($i['path']) ? '' : '（'.$i['path'].'）')])));
            if ($rest !== []) {
                $out['export'] = $rest;
            }
        }
        if ($out !== []) {
            $b['reports'] = $out;
        }

        return $b;
    }

    /** 伙伴看审核单：相似商品只给相似度，不给对方是谁（不泄露别家商品） */
    private function forOwner(array $rv): array
    {
        unset($rv['similar_product_id']);
        if (isset($rv['reports']['fingerprint'])) {
            $rv['reports']['fingerprint'] = ['similarity' => $rv['reports']['fingerprint']['similarity'] ?? null];
        }

        return $rv;
    }

    private function writer(Request $r, string $productType, string $action): array
    {
        $s = Ctx::requireSeller($r, ...self::WRITE);
        $g = SellerGate::assert($this->gate->checkSeller($s, $productType, $action));

        return $s + ['membership_id' => $g['membership_id'] ?? null];
    }

    private function writerFor(Request $r, int $productId, string $action): array
    {
        $s = Ctx::requireSeller($r, ...self::WRITE);
        $p = $this->listings->owned($productId, $s);
        $g = SellerGate::assert($this->gate->checkSeller($s, (string) $p['product_type'], $action));

        return $s + ['membership_id' => $g['membership_id'] ?? null];
    }
}
