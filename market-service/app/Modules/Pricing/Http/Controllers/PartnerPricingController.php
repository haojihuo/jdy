<?php

namespace App\Modules\Pricing\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\Pricing\Services\PolicyResolver;
use App\Modules\Pricing\Services\PricingEngine;
use App\Modules\Pricing\Support\FieldRegistry;
use App\Support\Api;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴端「定价助手」（M2 §4.4、§7.1 partner-center_pricing）：实时校验、我的定价规则、价格待调整、同类参考。
 * 伙伴身份只由网关可信头推导（MarketContext::requireSeller）；商品必须是本伙伴的，否则一律 404（不泄露存在性）。
 */
final class PartnerPricingController extends Controller
{
    private const ROLES = ['owner', 'partner_admin', 'product_ops'];

    public function __construct(private readonly PricingEngine $engine, private readonly PolicyResolver $resolver, private readonly Catalog $catalog) {}

    public function validate(Request $r): JsonResponse
    {
        $seller = Ctx::requireSeller($r, ...self::ROLES);
        $b = $r->validate(['product_id' => 'nullable|integer|min:1', 'product_type' => 'nullable|string|max:16', 'template_subtype' => 'nullable|string|max:16', 'category_ids' => 'nullable|array',
            'listing_role_id' => 'nullable|integer|min:1', 'sku' => 'nullable|array', 'sku.sku_id' => 'nullable|integer', 'sku.pricing_mode' => 'nullable|string|max:16', 'sku.price_cents' => 'nullable|integer|min:0',
            'promo' => 'nullable|array', 'promo.price_cents' => 'nullable|integer|min:0', 'bundle' => 'nullable|array', 'bundle_kind' => 'nullable|string|max:16']);
        $this->own($seller, $b['product_id'] ?? null, $b['sku']['sku_id'] ?? null);
        $b['subject_id'] = (int) $seller['subject_id']; // 不收前端传的伙伴 id

        return Api::ok($this->engine->check($b));
    }

    /** 我的定价规则：按商品类型列出对我生效的全部字段（值、来源层、是否锁定），可读文字 */
    public function policy(Request $r): JsonResponse
    {
        $seller = Ctx::requireSeller($r, ...self::ROLES);
        $b = $r->validate(['product_id' => 'nullable|integer|min:1', 'product_type' => 'nullable|string|max:16', 'category_id' => 'nullable|integer']);
        if (! empty($b['product_id'])) {
            $p = $this->own($seller, (int) $b['product_id']);
            $ctx = $this->engine->contextFor($p);
        } else {
            $ctx = ['product_type' => $b['product_type'] ?? 'APP_SYSTEM', 'category_ids' => isset($b['category_id']) ? [(int) $b['category_id']] : [], 'partner_id' => (int) $seller['subject_id']]
                + $this->engine->partnerDims((int) $seller['subject_id']);
        }
        $res = $this->resolver->resolve($ctx);
        $fields = FieldRegistry::fields();
        $items = array_map(fn ($t) => $t + ['name' => $fields[$t['field']]['name'] ?? $t['field'], 'group' => $fields[$t['field']]['group'] ?? null,
            'layer_name' => FieldRegistry::LAYER_NAMES[$t['layer']] ?? '默认'], $res['trace']);

        return Api::ok(['items' => $items, 'fee' => $this->resolver->commission($res['policy'], $ctx)]);
    }

    /** 价格待调整：越界商品、宽限截止时间、具体哪条不合规 */
    public function needsAdjust(Request $r): JsonResponse
    {
        $seller = Ctx::requireSeller($r, ...self::ROLES);
        $rows = DB::table('mkt_products as p')->join('mkp_adjust_states as a', 'a.product_id', '=', 'p.id')->where('p.owner_partner_id', (int) $seller['subject_id'])
            ->orderBy('a.since')->get(['p.id', 'p.title', 'p.status', 'p.price_status', 'a.since', 'a.grace_days', 'a.errors']);

        return Api::ok(['items' => $rows->map(fn ($x) => ['product_id' => (int) $x->id, 'title' => $x->title, 'status' => $x->status, 'price_status' => $x->price_status,
            'deadline_at' => Clock::parse((string) $x->since)?->addDays((int) $x->grace_days)->toIso8601String(), 'errors' => Clock::decode($x->errors)])->all()]);
    }

    /** 同类参考：P25 / P50 / P75，不显示具体对手 */
    public function reference(Request $r): JsonResponse
    {
        Ctx::requireSeller($r, ...self::ROLES);
        $b = $r->validate(['product_type' => 'required|string|max:16', 'category_id' => 'nullable|integer']);
        $s = $this->engine->suggested([], ['product_type' => $b['product_type'], 'category_ids' => isset($b['category_id']) ? [(int) $b['category_id']] : []]);

        return Api::ok(['p25_cents' => $s['p25'], 'p50_cents' => $s['cents'], 'p75_cents' => $s['p75'], 'basis' => $s['basis']]);
    }

    /**
     * MKI 集成：改价额度——本伙伴每个公开规格近 30 天改价次数、上限、下次可改时间（规则 price_change_limit，按商品各自的策略解析）。
     * 汇总取最紧的一条（已用最多 / 下次可改最晚），给「定价助手 · 改价额度」页。
     */
    public function changeQuota(Request $r): JsonResponse
    {
        $seller = Ctx::requireSeller($r, ...self::ROLES);
        $items = [];
        $limits = [];
        $products = DB::table('mkt_products')->where('owner_partner_id', (int) $seller['subject_id'])->whereNotIn('status', ['ARCHIVED', 'FORCE_DELISTED'])
            ->where('product_type', '<>', 'BUNDLE')->orderByDesc('id')->limit(100)->pluck('id');
        foreach ($products as $pid) {
            $p = $this->catalog->product((int) $pid);
            if ($p === null) {
                continue;
            }
            $policy = $this->resolver->resolve($this->engine->contextFor($p, null, true))['policy'];
            $limits[] = (array) ($policy['price_change_limit'] ?? []);
            foreach (DB::table('mkt_skus')->where('product_id', (int) $pid)->whereNull('private_company_id')->orderBy('id')->get(['id', 'name']) as $sku) {
                $items[] = ['product_id' => (int) $pid, 'product_title' => $p['title'], 'sku_id' => (int) $sku->id, 'sku_name' => $sku->name]
                    + $this->engine->changeQuota((int) $sku->id, $policy);
            }
        }
        $lim = $limits[0] ?? [];
        $worst = collect($items)->sortByDesc('used_30d')->first();

        return Api::ok(['used_30d' => (int) ($worst['used_30d'] ?? 0), 'max_30d' => $worst['max_30d'] ?? ($lim['max_changes_per_30d'] ?? null),
            'min_interval_hours' => $lim['min_interval_hours'] ?? null, 'raise_cooldown_days' => $lim['raise_cooldown_days'] ?? null,
            'next_allowed_at' => collect($items)->pluck('next_allowed_at')->filter()->sort()->last(), 'items' => $items]);
    }

    private function own(array $seller, mixed $productId, mixed $skuId = null): ?array
    {
        if (! $productId) {
            if ($skuId) {
                throw MarketException::validation(['product_id' => ['带 sku_id 时必须带 product_id']]);
            }

            return null;
        }
        $p = $this->catalog->product((int) $productId);
        if ($p === null || (int) $p['owner_partner_id'] !== (int) $seller['subject_id']) {
            throw MarketException::productNotFound();
        }
        if ($skuId && (int) DB::table('mkt_skus')->where('id', (int) $skuId)->value('product_id') !== (int) $p['id']) {
            throw MarketException::notFound('SKU 不存在');
        }

        return $p;
    }
}
