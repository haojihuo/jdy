<?php

namespace App\Modules\Promo\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Core\Services\Features;
use App\Modules\Promo\Services\PromoEngine;
use App\Modules\Promo\Services\PromoRules;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 活动：平台端 /market/admin/promo（限时折扣、组合活动 ← flash_sale；券、满减、加价购 ← coupon）；企业端 /market/coupons（可领、领券、我的券）。
 * 一期只做平台活动（伙伴活动 bearer = PARTNER 的入口由 MB / MS2 在伙伴端开，数据与计算在这里）。
 */
final class PromoController extends Controller
{
    private const KIND_FEATURE = ['FLASH_SALE' => 'flash_sale', 'BUNDLE_DEAL' => 'flash_sale', 'COUPON' => 'coupon', 'FULL_REDUCTION' => 'coupon', 'ADD_ON_PURCHASE' => 'coupon'];

    public function __construct(private readonly PromoEngine $promo, private readonly Features $features, private readonly AuditLogger $audit) {}

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mkc_campaigns')->orderByDesc('id');
        foreach (['kind', 'status'] as $f) {
            $r->filled($f) && $q->where($f, $r->query($f));
        }

        return Api::ok(Api::page($q, $r, fn ($c) => $this->shape($c)));
    }

    public function show(int $id): JsonResponse
    {
        $c = DB::table('mkc_campaigns')->where('id', $id)->first() ?? throw MarketException::notFound('活动不存在');

        return Api::ok($this->shape($c) + ['items' => DB::table('mkc_campaign_items')->where('campaign_id', $id)->get()->all()]);
    }

    public function store(Request $r): JsonResponse
    {
        $b = $this->validated($r, true);
        $this->features->assert(self::KIND_FEATURE[$b['kind']]);
        $b['rules'] = PromoRules::check($b['kind'], $b['rules'] ?? null, isset($b['budget_cents']) ? (int) $b['budget_cents'] : null);
        $id = (int) DB::table('mkc_campaigns')->insertGetId([
            'code' => $b['code'] ?? 'PC'.Clock::now()->format('ymdHis').random_int(100, 999), 'kind' => $b['kind'], 'name' => $b['name'], 'bearer' => 'PLATFORM',
            'starts_at' => $b['starts_at'] ?? null, 'ends_at' => $b['ends_at'] ?? null, 'status' => 'DRAFT', 'rules' => Clock::json($b['rules'] ?? null),
            'budget_cents' => $b['budget_cents'] ?? null, 'created_by' => Ctx::userId($r), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->saveItems($id, $b['items'] ?? []);
        $this->audit->log($r, 'promo.create', 'campaign', $id, null, $b, Ctx::userId($r), Ctx::companyId($r));

        return Api::ok($this->shape(DB::table('mkc_campaigns')->where('id', $id)->first()));
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $c = DB::table('mkc_campaigns')->where('id', $id)->first() ?? throw MarketException::notFound('活动不存在');
        $this->features->assert(self::KIND_FEATURE[$c->kind]);
        if ($c->status !== 'DRAFT') {
            throw MarketException::stateConflict((string) $c->status, ['DRAFT'], '只有草稿能改；进行中的活动请先结束');
        }
        $b = $this->validated($r, false);
        $budget = isset($b['budget_cents']) ? (int) $b['budget_cents'] : ($c->budget_cents !== null ? (int) $c->budget_cents : null);
        $rules = PromoRules::check((string) $c->kind, $b['rules'] ?? Clock::decode($c->rules), $budget);
        if (isset($b['rules'])) {
            $b['rules'] = $rules;
        }
        DB::table('mkc_campaigns')->where('id', $id)->update(array_filter(['name' => $b['name'] ?? null, 'starts_at' => $b['starts_at'] ?? null, 'ends_at' => $b['ends_at'] ?? null,
            'rules' => isset($b['rules']) ? Clock::json($b['rules']) : null, 'budget_cents' => $b['budget_cents'] ?? null], fn ($v) => $v !== null) + ['updated_at' => now()]);
        if (isset($b['items'])) {
            $this->saveItems($id, $b['items']);
        }
        $this->audit->log($r, 'promo.update', 'campaign', $id, $c, $b, Ctx::userId($r), Ctx::companyId($r));

        return Api::ok($this->shape(DB::table('mkc_campaigns')->where('id', $id)->first()));
    }

    public function status(Request $r, int $id, string $to): JsonResponse
    {
        $c = DB::table('mkc_campaigns')->where('id', $id)->first() ?? throw MarketException::notFound('活动不存在');
        $this->features->assert(self::KIND_FEATURE[$c->kind]);
        $map = ['activate' => [['DRAFT'], 'ACTIVE'], 'end' => [['ACTIVE'], 'ENDED'], 'cancel' => [['DRAFT', 'ACTIVE'], 'CANCELLED']];
        [$from, $target] = $map[$to] ?? throw MarketException::validation(['action' => ['不支持的操作']]);
        if ($target === 'ACTIVE' && in_array($c->kind, ['FLASH_SALE', 'BUNDLE_DEAL'], true) && ! DB::table('mkc_campaign_items')->where('campaign_id', $id)->exists()) {
            throw MarketException::validation(['items' => ['限时折扣至少要有一个商品']]);
        }
        if ($target === 'ACTIVE') {
            PromoRules::check((string) $c->kind, Clock::decode($c->rules), $c->budget_cents !== null ? (int) $c->budget_cents : null);
        }
        $won = DB::table('mkc_campaigns')->where('id', $id)->whereIn('status', $from)->update(['status' => $target, 'updated_at' => now()]);
        if ($won !== 1) {
            throw MarketException::stateConflict((string) $c->status, $from);
        }
        $this->audit->log($r, 'promo.'.$to, 'campaign', $id, ['status' => $c->status], ['status' => $target], Ctx::userId($r), Ctx::companyId($r));

        return Api::ok($this->shape(DB::table('mkc_campaigns')->where('id', $id)->first()));
    }

    // ---------- 企业端 ----------
    public function available(Request $r): JsonResponse
    {
        $now = Clock::ts();
        $rows = DB::table('mkc_campaigns')->where('kind', 'COUPON')->where('status', 'ACTIVE')->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->orderByDesc('id')->limit(100)->get();
        $mine = DB::table('mkc_coupons')->where('company_id', Ctx::companyId($r))->selectRaw('campaign_id, count(*) c')->groupBy('campaign_id')->pluck('c', 'campaign_id');

        // 预算、已用、已发数量是平台内部数据，不给企业端
        return Api::ok(['items' => $rows->map(function ($c) use ($mine) {
            $rules = Clock::decode($c->rules);
            $claimed = (int) ($mine[$c->id] ?? 0);
            $limit = max(1, (int) ($rules['per_company_limit'] ?? 1));

            return array_diff_key($this->shape($c), array_flip(['budget_cents', 'used_cents', 'issued'])) + ['claimed' => $claimed, 'limit' => $limit,
                'claimable' => $claimed < $limit && (! isset($rules['total']) || (int) $c->issued < (int) $rules['total'])];
        })->all()]);
    }

    public function claim(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->promo->claim($id, Ctx::companyId($r), Ctx::userId($r)));
    }

    public function mine(Request $r): JsonResponse
    {
        $q = DB::table('mkc_coupons as c')->join('mkc_campaigns as m', 'm.id', '=', 'c.campaign_id')->where('c.company_id', Ctx::companyId($r))->orderByDesc('c.id')
            ->select('c.coupon_no', 'c.status', 'c.valid_from', 'c.valid_to', 'c.order_no', 'c.off_cents', 'm.name', 'm.rules', 'm.bearer');
        $r->filled('status') && $q->where('c.status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($x) => ['coupon_no' => $x->coupon_no, 'status' => $x->status, 'valid_from' => $x->valid_from, 'valid_to' => $x->valid_to,
            'order_no' => $x->order_no, 'off_cents' => (int) $x->off_cents, 'name' => $x->name, 'rules' => Clock::decode($x->rules)]));
    }

    private function validated(Request $r, bool $create): array
    {
        return $r->validate([
            'kind' => ($create ? 'required' : 'prohibited').'|in:FLASH_SALE,BUNDLE_DEAL,COUPON,FULL_REDUCTION,ADD_ON_PURCHASE', 'code' => 'nullable|string|max:48|unique:mkc_campaigns,code',
            'name' => ($create ? 'required' : 'nullable').'|string|max:128', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date|after:starts_at',
            'rules' => 'nullable|array', 'budget_cents' => 'nullable|integer|min:0', 'items' => 'nullable|array|max:500',
            'items.*.sku_id' => 'required|integer|min:1', 'items.*.promo_price_cents' => 'nullable|integer|min:0', 'items.*.stock' => 'nullable|integer|min:0',
        ]);
    }

    private function saveItems(int $campaignId, array $items): void
    {
        DB::table('mkc_campaign_items')->where('campaign_id', $campaignId)->delete();
        foreach ($items as $it) {
            $sku = DB::table('mkt_skus')->where('id', (int) $it['sku_id'])->first() ?? throw MarketException::validation(['items' => ['SKU '.$it['sku_id'].' 不存在']]);
            if (isset($it['promo_price_cents']) && (int) $it['promo_price_cents'] > (int) $sku->list_price_cents) {
                throw MarketException::validation(['items' => ['活动价不能高于标价']]);
            }
            DB::table('mkc_campaign_items')->insert(['campaign_id' => $campaignId, 'product_id' => (int) $sku->product_id, 'sku_id' => (int) $sku->id,
                'promo_price_cents' => $it['promo_price_cents'] ?? null, 'stock' => $it['stock'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function shape(object $c): array
    {
        return ['id' => (int) $c->id, 'code' => $c->code, 'kind' => $c->kind, 'name' => $c->name, 'bearer' => $c->bearer, 'starts_at' => $c->starts_at, 'ends_at' => $c->ends_at,
            'status' => $c->status, 'rules' => Clock::decode($c->rules), 'budget_cents' => $c->budget_cents !== null ? (int) $c->budget_cents : null, 'used_cents' => (int) $c->used_cents, 'issued' => (int) $c->issued];
    }
}
