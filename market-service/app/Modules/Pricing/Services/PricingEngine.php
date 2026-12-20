<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Contracts\ListPricePricingResolver;
use App\Modules\Core\Contracts\PricingResolver;
use App\Modules\Core\Services\PartnerClient;
use App\Modules\Core\Support\BundleAllocator;
use App\Modules\Promo\Services\PromoEngine;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * MB 的 PricingResolver 实现（契约 §4.2，在 PricingServiceProvider 里 bind 覆盖 MA 的默认实现）。
 *
 * quote：价格本身（标价、限时折扣 flashPrice、组合三条硬线、凑单抵扣）仍由 MA 的 ListPricePricingResolver 算——那部分 MA 已有完整测试，
 *        重写只会制造两套口径；本引擎在其结果上按规则求出每个**伙伴**行的佣金（基础 → 等级阶梯 → 评分浮动 → 活动减免 → 夹紧），
 *        把解析后的策略存快照（内容哈希去重）写进 pricing_snapshot_id，并重算伙伴到手。平台自营行不动（佣金 10000 = 全归平台）。
 * validate：兼容 MA 的 {kind: sku|bundle} 形状，也支持 M2 §4.4 的伙伴实时校验形状（errors / warnings / allowed / fee / net / trace）。
 * resolve：ResolvedPolicy + trace。
 *
 * 价格只信服务端：伙伴身份、等级、评分全部由 market 按商品主人从 partner 取（P2 pricing-context，缓存 60 秒），不收前端传的。
 */
final class PricingEngine implements PricingResolver
{
    /** @var array<string, array> 同一次请求里按商品缓存的上下文 */
    private array $ctxCache = [];

    public function __construct(
        private readonly ListPricePricingResolver $base,
        private readonly PolicyResolver $resolver,
        private readonly Catalog $catalog,
        private readonly PromoEngine $promo,
        private readonly PartnerClient $partner,
    ) {}

    public function quote(array $lines, array $buyerCtx): array
    {
        $out = $this->base->quote($lines, $buyerCtx);
        $hasRules = $this->resolver->activeRules() !== [];
        foreach ($out['lines'] as &$row) {
            if ((int) ($row['owner_partner_id'] ?? 0) <= 0) {
                continue;
            }
            $product = $this->catalog->product((int) $row['product_id']);
            if ($product === null) {
                continue;
            }
            $ctx = $this->contextFor($product, $row['listing_role_id'] ?? null) + ['region' => $buyerCtx['region'] ?? null, 'industry' => $buyerCtx['industry'] ?? null];
            $r = $this->resolver->resolve($ctx);
            $fee = $this->resolver->commission($r['policy'], $ctx);
            $row['commission_bp'] = $fee['final_bp'];
            $row['partner_net_cents'] = intdiv(((int) $row['pay_cents'] + (int) $row['platform_borne_cents']) * (10000 - $row['commission_bp']), 10000);
            if ($hasRules) {
                $row['pricing_snapshot_id'] = $this->snapshot((int) $product['id'], (int) $product['owner_partner_id'], $r, $fee);
            }
        }
        unset($row);
        $out['totals'] = ListPricePricingResolver::totals($out['lines']);

        return $out;
    }

    public function resolve(array $ctx): array
    {
        if (! empty($ctx['product_id']) && empty($ctx['product_type'])) {
            $p = $this->catalog->product((int) $ctx['product_id']) ?? throw MarketException::productNotFound();
            $ctx = $this->contextFor($p, $ctx['listing_role_id'] ?? null) + $ctx;
        }
        $r = $this->resolver->resolve($ctx);
        $r['fee'] = $this->resolver->commission($r['policy'], $ctx);
        // 兼容 MA 默认实现的键：commission_bp
        $r['policy']['commission_bp'] = $r['fee']['final_bp'];

        return $r;
    }

    public function validate(array $input): array
    {
        if (isset($input['kind'])) {
            return $this->validateMaShape($input);
        }

        return $this->check($input);
    }

    /**
     * M2 §4.4：{product_id?, product_type?, template_subtype?, category_ids?, subject_id（服务端填）, listing_role_id?,
     *           sku:{sku_id?, pricing_mode, price_cents}, promo?:{price_cents, from, to}, bundle?:{price_cents, items:[{sku_id, qty}]}}
     */
    public function check(array $in): array
    {
        $product = ! empty($in['product_id']) ? ($this->catalog->product((int) $in['product_id']) ?? throw MarketException::productNotFound()) : null;
        $ctx = $product !== null ? $this->contextFor($product, $in['listing_role_id'] ?? null)
            : $this->virtualContext($in);
        $r = $this->resolver->resolve($ctx);
        $p = $r['policy'];
        $fee = $this->resolver->commission($p, $ctx);
        $type = (string) $ctx['product_type'];
        $errors = [];
        $warnings = [];
        $sku = (array) ($in['sku'] ?? []);
        $price = isset($sku['price_cents']) ? (int) $sku['price_cents'] : null;
        if ($sku !== []) {
            foreach ($this->skuErrors(['pricing_mode' => $sku['pricing_mode'] ?? 'ONE_TIME', 'list_price_cents' => $price ?? 0], $p, $type) as $e) {
                $errors[] = $e;
            }
            if (! empty($sku['sku_id']) && $price !== null) {
                [$errs, $warns] = $this->changeChecks((int) $sku['sku_id'], $price, $p);
                $errors = array_merge($errors, $errs);
                $warnings = array_merge($warnings, $warns);
            }
        }
        $suggested = $this->suggested($p, $ctx);
        if ($price !== null && $price > 0 && $suggested['cents'] !== null && $suggested['cents'] > 0 && abs($price - $suggested['cents']) * 2 > $suggested['cents']) {
            $warnings[] = ['code' => 'FAR_FROM_SUGGESTED', 'field' => 'sku.price_cents', 'msg' => '偏离建议价超过 50%（'.$suggested['basis'].'）'];
        }
        $promo = (array) ($in['promo'] ?? []);
        $promoNet = null;
        if ($promo !== [] && $price !== null) {
            $errors = array_merge($errors, $this->promoErrors($promo, $price, $p));
            $promoNet = $this->net((int) ($promo['price_cents'] ?? 0), $fee, $p);
        }
        $alloc = null;
        if (! empty($in['bundle'])) {
            [$bErrs, $alloc] = $this->bundleErrors((array) $in['bundle'], $p, (string) ($ctx['bundle_kind'] ?? 'SAME_OWNER'));
            $errors = array_merge($errors, $bErrs);
        }
        $listNet = $price !== null ? $this->net($price, $fee, $p) : null;
        if ($price !== null && $price > 0 && $listNet !== null && $listNet['net_cents'] < (int) ($p['partner_net_min_cents'] ?? 0)) {
            $errors[] = ['code' => 'NET_BELOW_MIN', 'field' => 'sku.price_cents', 'allowed' => ['gte_net' => (int) $p['partner_net_min_cents']], 'message' => '到手低于平台最低到手 ¥'.number_format((int) $p['partner_net_min_cents'] / 100, 2), 'trace' => []];
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'allowed' => ['pricing_modes' => array_values((array) ($p['pricing_modes'] ?? [])), 'price_range_cents' => [(int) ($p['price_min_cents'] ?? 0), isset($p['price_max_cents']) ? (int) $p['price_max_cents'] : null],
                'suggested_cents' => $suggested['cents'], 'suggested_basis' => $suggested['basis'], 'promo_floor_cents' => $p['promo_price_floor_cents'] ?? null,
                'discount_max_pct' => $p['discount_max_pct'] ?? null, 'bundle_discount_max_pct' => $p['bundle_discount_max_pct'] ?? null, 'free_allowed' => (bool) ($p['free_allowed'] ?? true)],
            'fee' => $fee,
            'net' => ['list_net_cents' => $listNet['net_cents'] ?? null, 'promo_net_cents' => $promoNet['net_cents'] ?? null, 'retention_cents' => $listNet['retention_cents'] ?? 0,
                'change_quota' => ! empty($sku['sku_id']) ? $this->changeQuota((int) $sku['sku_id'], $p) : null],
            'alloc' => $alloc,
            'trace' => $r['trace'],
        ];
    }

    /** 单个 SKU 是否符合策略（提审、上架、改价、规则变更扫描共用） @return list<array> */
    public function skuErrors(array $sku, array $p, string $type): array
    {
        $errors = [];
        $mode = (string) ($sku['pricing_mode'] ?? 'ONE_TIME');
        $price = (int) ($sku['list_price_cents'] ?? 0);
        if (isset($p['pricing_modes']) && ! in_array($mode, (array) $p['pricing_modes'], true)) {
            $errors[] = ['code' => 'PRICING_MODE_NOT_ALLOWED', 'field' => 'sku.pricing_mode', 'allowed' => array_values((array) $p['pricing_modes']), 'message' => '当前规则不允许「'.$mode.'」定价模式', 'trace' => []];
        }
        if ($mode === 'FREE' || $price === 0) {
            if (($p['free_allowed'] ?? true) === false) {
                $errors[] = ['code' => 'PRICING_MODE_NOT_ALLOWED', 'field' => 'sku.pricing_mode', 'allowed' => ['free' => false], 'message' => '这类商品不允许免费', 'trace' => []];
            }
            if ($mode === 'FREE' && $price !== 0) {
                $errors[] = ['code' => 'PRICE_OUT_OF_RANGE', 'field' => 'sku.price_cents', 'allowed' => ['eq' => 0], 'message' => '免费商品价格必须为 0', 'trace' => []];
            }

            return $errors;
        }
        if ($mode === 'QUOTE') {
            return $errors;
        }
        $min = (int) ($p['price_min_cents'] ?? 0);
        $max = isset($p['price_max_cents']) ? (int) $p['price_max_cents'] : null;
        if ($price < $min || ($max !== null && $price > $max)) {
            $errors[] = ['code' => 'PRICE_OUT_OF_RANGE', 'field' => 'sku.price_cents', 'allowed' => ['gte' => $min, 'lte' => $max],
                'message' => '标价须在 ¥'.number_format($min / 100, 2).($max !== null ? ' ~ ¥'.number_format($max / 100, 2) : ' 以上'), 'trace' => []];
        }

        return $errors;
    }

    /** 商品 → 规则求值上下文（伙伴维度从 partner P2 取，缓存 60 秒；$soft = 取不到就只按商品维度算，用于影响面 / 扫描） */
    public function contextFor(array $product, mixed $listingRoleId = null, bool $soft = false): array
    {
        $pid = (int) $product['id'];
        $key = $pid.':'.(int) $listingRoleId.':'.(int) $soft;
        if (isset($this->ctxCache[$key])) {
            return $this->ctxCache[$key];
        }
        $cats = DB::table('mkt_product_categories')->where('product_id', $pid)->pluck('category_id')->map(fn ($v) => (int) $v)->all();
        if (! empty($product['back_category_id'])) {
            $cats[] = (int) $product['back_category_id'];
        }
        $ctx = ['product_id' => $pid, 'product_type' => (string) $product['product_type'], 'template_subtype' => $product['template_subtype'] ?? null,
            'bundle_kind' => $product['bundle_kind'] ?? null, 'category_ids' => array_values(array_unique($cats)), 'partner_id' => (int) ($product['owner_partner_id'] ?? 0)];
        $sid = (int) ($product['owner_partner_id'] ?? 0);
        if ($sid > 0 && $this->resolver->needsPartnerContext()) {
            try {
                $ctx += $this->partnerDims($sid, $listingRoleId ?? ($product['listing_role_id'] ?? null));
            } catch (MarketException $e) {
                if (! $soft) {
                    throw $e; // 下单 / 提审：问不到伙伴等级就不出价（fail-closed，契约「价格只信服务端」）
                }
            }
        }

        return $this->ctxCache[$key] = $ctx;
    }

    /** P2：伙伴等级、套餐、角色、评分（缓存 60 秒） */
    public function partnerDims(int $subjectId, mixed $membershipId = null): array
    {
        $key = 'mkp:pctx:'.$subjectId.':'.(int) $membershipId;
        $d = Cache::get($key);
        if (! is_array($d)) {
            $d = $this->partner->get('/market/pricing-context?subject_id='.$subjectId.($membershipId ? '&membership_id='.(int) $membershipId : ''));
            Cache::put($key, $d, 60);
        }

        return ['partner_level' => $d['level'] ?? null, 'partner_plan_id' => $d['plan_id'] ?? null, 'partner_plan_code' => $d['plan_code'] ?? null,
            'partner_role_type' => $d['role_type_code'] ?? null, 'score' => isset($d['score']) ? (float) $d['score'] : null, 'score_band' => $d['score_band'] ?? null,
            'membership_id' => $d['membership_id'] ?? null, 'partner_status' => $d['status'] ?? null];
    }

    private function virtualContext(array $in): array
    {
        $ctx = ['product_type' => (string) ($in['product_type'] ?? 'APP_SYSTEM'), 'template_subtype' => $in['template_subtype'] ?? null, 'bundle_kind' => $in['bundle_kind'] ?? null,
            'category_ids' => array_map('intval', (array) ($in['category_ids'] ?? [])), 'partner_id' => (int) ($in['subject_id'] ?? 0)];
        if ($ctx['partner_id'] > 0) {
            $ctx += $this->partnerDims($ctx['partner_id'], $in['listing_role_id'] ?? null);
        } else {
            // 平台试算器：直接给维度
            foreach (['partner_level', 'partner_plan_code', 'partner_role_type', 'score', 'score_band', 'region', 'industry'] as $k) {
                if (isset($in[$k])) {
                    $ctx[$k] = $in[$k];
                }
            }
        }

        return $ctx;
    }

    private function net(int $cents, array $fee, array $p): array
    {
        $commission = max(intdiv($cents * $fee['final_bp'], 10000), $cents > 0 ? (int) $fee['fixed_cents'] : 0);
        $retention = intdiv($cents * (int) ($p['quality_retention_pct'] ?? 0), 100);

        return ['commission_cents' => $commission, 'retention_cents' => $retention, 'net_cents' => max(0, $cents - $commission - $retention)];
    }

    private function promoErrors(array $promo, int $price, array $p): array
    {
        $errors = [];
        $pp = (int) ($promo['price_cents'] ?? 0);
        if ($price > 0 && isset($p['discount_max_pct']) && ($price - $pp) * 100 > (int) $p['discount_max_pct'] * $price) {
            $errors[] = ['code' => 'DISCOUNT_EXCEEDS_CAP', 'field' => 'promo.price_cents', 'allowed' => ['gte' => (int) ceil($price * (100 - (int) $p['discount_max_pct']) / 100)], 'message' => '促销折扣不能超过 '.$p['discount_max_pct'].'%', 'trace' => []];
        }
        if (isset($p['promo_price_floor_cents']) && $pp < (int) $p['promo_price_floor_cents']) {
            $errors[] = ['code' => 'DISCOUNT_EXCEEDS_CAP', 'field' => 'promo.price_cents', 'allowed' => ['gte' => (int) $p['promo_price_floor_cents']], 'message' => '促销价低于下限', 'trace' => []];
        }
        $from = Clock::parse($promo['from'] ?? null);
        $to = Clock::parse($promo['to'] ?? null);
        if ($from && $to && isset($p['promo_max_days']) && $from->diffInDays($to) > (int) $p['promo_max_days']) {
            $errors[] = ['code' => 'PROMO_TOO_LONG', 'field' => 'promo.to', 'allowed' => ['max_days' => (int) $p['promo_max_days']], 'message' => '单次促销最长 '.$p['promo_max_days'].' 天', 'trace' => []];
        }

        return $errors;
    }

    /** @return array{0: list<array>, 1: ?array} */
    private function bundleErrors(array $bundle, array $p, string $kind): array
    {
        $items = [];
        foreach ((array) ($bundle['items'] ?? []) as $it) {
            $sku = $this->catalog->sku((int) ($it['sku_id'] ?? 0));
            if ($sku === null) {
                return [[['code' => 'VALIDATION_FAILED', 'field' => 'bundle.items', 'allowed' => null, 'message' => '子项 SKU 不存在', 'trace' => []]], null];
            }
            $flash = $this->promo->flashPrice((int) $sku['id']);
            $items[] = ['base_cents' => ($flash['price_cents'] ?? (int) $sku['list_price_cents']) * max(1, (int) ($it['qty'] ?? 1)), 'mode' => $it['alloc_mode'] ?? 'BY_LIST_PRICE',
                'fixed_cents' => $it['alloc_fixed_cents'] ?? null, 'floor_cents' => $it['alloc_floor_cents'] ?? null];
        }
        $n = count($items);
        if ($n < 2 || $n > 8) {
            return [[['code' => 'VALIDATION_FAILED', 'field' => 'bundle.items', 'allowed' => ['min' => 2, 'max' => 8], 'message' => '组合子项要 2~8 个', 'trace' => []]], null];
        }
        try {
            $r = BundleAllocator::allocate((int) ($bundle['price_cents'] ?? 0), $items, (int) ($p['bundle_discount_max_pct'] ?? 40), false, $kind !== 'ADD_ON');
        } catch (MarketException $e) {
            return [[['code' => $e->errorCode, 'field' => 'bundle.'.($e->data['field'] ?? 'price_cents'), 'allowed' => $e->data['allowed'] ?? null, 'message' => $e->getMessage(), 'trace' => $e->data['trace'] ?? []]], null];
        }

        return [[], $r];
    }

    /** E 组：改价频率、最小间隔、涨价冷却（错误）；大幅涨价、跌破 90 天最低成交价（提醒进人审） */
    private function changeChecks(int $skuId, int $price, array $p): array
    {
        $sku = $this->catalog->sku($skuId);
        if ($sku === null || (int) $sku['list_price_cents'] === $price) {
            return [[], []];
        }
        $errors = [];
        $warnings = [];
        $lim = (array) ($p['price_change_limit'] ?? []);
        $now = Clock::now();
        $q = DB::table('mkp_price_changes')->where('sku_id', $skuId)->where('kind', 'LIST');
        $n30 = (clone $q)->where('created_at', '>=', $now->subDays(30)->format('Y-m-d H:i:s'))->count();
        if (isset($lim['max_changes_per_30d']) && $n30 >= (int) $lim['max_changes_per_30d']) {
            $errors[] = ['code' => 'PRICE_CHANGE_TOO_FREQUENT', 'field' => 'sku.price_cents', 'allowed' => ['max_30d' => (int) $lim['max_changes_per_30d']], 'message' => '近 30 天改价次数已用完', 'trace' => []];
        }
        $last = (clone $q)->orderByDesc('id')->first();
        if ($last && isset($lim['min_interval_hours']) && Clock::parse((string) $last->created_at)?->addHours((int) $lim['min_interval_hours']) > $now) {
            $errors[] = ['code' => 'PRICE_CHANGE_TOO_FREQUENT', 'field' => 'sku.price_cents', 'allowed' => ['min_interval_hours' => (int) $lim['min_interval_hours']], 'message' => '两次改价至少间隔 '.$lim['min_interval_hours'].' 小时', 'trace' => []];
        }
        if ($price > (int) $sku['list_price_cents'] && isset($lim['raise_cooldown_days'])) {
            $lastRaise = (clone $q)->whereColumn('new_cents', '>', 'old_cents')->orderByDesc('id')->first();
            if ($lastRaise && Clock::parse((string) $lastRaise->created_at)?->addDays((int) $lim['raise_cooldown_days']) > $now) {
                $errors[] = ['code' => 'PRICE_CHANGE_TOO_FREQUENT', 'field' => 'sku.price_cents', 'allowed' => ['raise_cooldown_days' => (int) $lim['raise_cooldown_days']], 'message' => '涨价后 '.$lim['raise_cooldown_days'].' 天内不能再涨', 'trace' => []];
            }
            // M2 §4.5：促销结束后冷却期内不得提高标价（防先涨后降）
            $promoEnd = DB::table('mkp_price_changes')->where('sku_id', $skuId)->where('kind', 'PROMO')->max('created_at');
            if ($promoEnd && Clock::parse((string) $promoEnd)?->addDays((int) $lim['raise_cooldown_days']) > $now) {
                $errors[] = ['code' => 'PRICE_CHANGE_TOO_FREQUENT', 'field' => 'sku.price_cents', 'allowed' => ['raise_cooldown_days' => (int) $lim['raise_cooldown_days']], 'message' => '促销结束后冷却期内不能涨价', 'trace' => []];
            }
        }
        $th = (array) ($p['price_review_threshold'] ?? []);
        $old = (int) $sku['list_price_cents'];
        if (isset($th['raise_pct']) && $old > 0 && ($price - $old) * 100 > (int) $th['raise_pct'] * $old) {
            $warnings[] = ['code' => 'PRICE_NEEDS_REVIEW', 'field' => 'sku.price_cents', 'msg' => '涨价超过 '.$th['raise_pct'].'%，将进入人工复核'];
        }
        $low90 = DB::table('mkt_deal_prices')->where('sku_id', $skuId)->where('dealt_at', '>=', $now->subDays(90)->format('Y-m-d H:i:s'))->min('price_cents');
        if (isset($th['below_90d_low_pct']) && $low90 && $price * 100 < (100 - (int) $th['below_90d_low_pct']) * (int) $low90) {
            $warnings[] = ['code' => 'PRICE_NEEDS_REVIEW', 'field' => 'sku.price_cents', 'msg' => '低于近 90 天最低成交价 '.$th['below_90d_low_pct'].'%，将进入人工复核'];
        }

        return [$errors, $warnings];
    }

    public function changeQuota(int $skuId, array $p): array
    {
        $lim = (array) ($p['price_change_limit'] ?? []);
        $used = DB::table('mkp_price_changes')->where('sku_id', $skuId)->where('kind', 'LIST')->where('created_at', '>=', Clock::now()->subDays(30)->format('Y-m-d H:i:s'))->count();
        $last = DB::table('mkp_price_changes')->where('sku_id', $skuId)->where('kind', 'LIST')->max('created_at');
        $next = $last && isset($lim['min_interval_hours']) ? Clock::parse((string) $last)?->addHours((int) $lim['min_interval_hours']) : null;

        return ['used_30d' => $used, 'max_30d' => $lim['max_changes_per_30d'] ?? null, 'next_allowed_at' => $next && $next > Clock::now() ? $next->toIso8601String() : null];
    }

    /** 建议价：固定值，或同类（同商品类型、有类目时同类目）在售伙伴商品标价中位数 / P25~P75 */
    public function suggested(array $p, array $ctx): array
    {
        $s = $p['suggested_price'] ?? null;
        if (is_int($s) || (is_numeric($s) && ! is_array($s))) {
            return ['cents' => (int) $s, 'basis' => '平台建议价', 'p25' => null, 'p75' => null];
        }
        $q = DB::table('mkt_skus as s')->join('mkt_products as p', 'p.id', '=', 's.product_id')->where('p.status', 'ON_SALE')->where('p.product_type', $ctx['product_type'])
            ->where('s.status', 'ACTIVE')->whereNull('s.private_company_id')->where('s.list_price_cents', '>', 0);
        if (! empty($ctx['category_ids'])) {
            $q->whereIn('p.id', DB::table('mkt_product_categories')->whereIn('category_id', $ctx['category_ids'])->select('product_id'));
        }
        if (! empty($ctx['product_id'])) {
            $q->where('p.id', '<>', $ctx['product_id']);
        }
        $prices = $q->orderBy('s.list_price_cents')->limit(2000)->pluck('s.list_price_cents')->map(fn ($v) => (int) $v)->all();
        $n = count($prices);
        if ($n < 3) {
            return ['cents' => null, 'basis' => '同类商品不足 3 件，暂无建议价', 'p25' => null, 'p75' => null];
        }
        $at = fn (float $q) => $prices[(int) floor(($n - 1) * $q)];

        return ['cents' => $at(0.5), 'basis' => '同类 '.$n.' 件商品中位数', 'p25' => $at(0.25), 'p75' => $at(0.75)];
    }

    private function snapshot(int $productId, int $ownerId, array $r, array $fee): string
    {
        $policy = $r['policy'] + ['commission' => $fee];
        ksort($policy);
        $json = (string) json_encode($policy, JSON_UNESCAPED_UNICODE);
        $id = 'PS'.substr(sha1($productId.'|'.$json.'|'.implode(',', $r['rules'])), 0, 30);
        DB::table('mkp_pricing_snapshots')->insertOrIgnore(['snapshot_id' => $id, 'product_id' => $productId, 'owner_partner_id' => $ownerId, 'policy' => $json,
            'rules' => Clock::json($r['rules']), 'created_at' => now()]);

        return $id;
    }

    private function validateMaShape(array $input): array
    {
        $base = $this->base->validate($input);
        if (! $base['ok'] || ($input['kind'] ?? '') !== 'sku' || empty($input['product_id'])) {
            return $base;
        }
        $product = $this->catalog->product((int) $input['product_id']);
        if ($product === null || (int) $product['owner_partner_id'] <= 0) {
            return $base;
        }
        $p = $this->resolver->resolve($this->contextFor($product))['policy'];
        $errs = $this->skuErrors(['pricing_mode' => $input['pricing_mode'] ?? 'ONE_TIME', 'list_price_cents' => (int) ($input['list_price_cents'] ?? 0)], $p, (string) $product['product_type']);

        return ['ok' => $errs === [], 'errors' => $errs];
    }
}
