<?php

namespace App\Modules\Promo\Services;

use App\Modules\Core\Services\Features;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 营销计算（MA · Promo）。定价解析器（默认实现与 MB 的引擎）调 flashPrice 拿限时折扣 / 组合活动价；
 * Checkout 在定价之后调 applyOrderPromos 算券与满减；Orders 在支付 / 关单时调 commit / release。
 *
 * 成本承担（M1 §7 结论、M2 §5）：
 *   bearer = PLATFORM → 优惠由平台出，**不影响伙伴结算基数**（行上记 platform_borne_cents，结算基数 = 实付 + 平台承担）；
 *   bearer = PARTNER  → 从伙伴分摊额扣（结算基数 = 实付）。
 * 开关：限时折扣 / 组合活动 = flash_sale；券、满减、加价购 = coupon。开关关闭时一律不生效（已锁定的照常结算）。
 */
final class PromoEngine
{
    public function __construct(private readonly Features $features, private readonly DealLocks $deals) {}

    /** 某 SKU 当前有效的限时折扣 / 组合活动价：{campaign_id, price_cents, bearer} 或 null */
    public function flashPrice(int $skuId): ?array
    {
        if (! $this->features->on('flash_sale')) {
            return null;
        }
        $now = Clock::ts();
        $row = DB::table('mkc_campaign_items as i')->join('mkc_campaigns as c', 'c.id', '=', 'i.campaign_id')
            ->whereIn('c.kind', ['FLASH_SALE', 'BUNDLE_DEAL'])->where('c.status', 'ACTIVE')->where('i.sku_id', $skuId)
            ->where(fn ($q) => $q->whereNull('c.starts_at')->orWhere('c.starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('c.ends_at')->orWhere('c.ends_at', '>', $now))
            ->where(fn ($q) => $q->whereNull('i.stock')->orWhereColumn('i.sold', '<', 'i.stock'))
            ->whereNotNull('i.promo_price_cents')
            ->orderBy('i.promo_price_cents')->select('c.id as campaign_id', 'i.promo_price_cents', 'c.bearer')->first();

        return $row === null ? null : ['campaign_id' => (int) $row->campaign_id, 'price_cents' => (int) $row->promo_price_cents, 'bearer' => (string) $row->bearer];
    }

    /** 加价购价：订单（不含换购行）合计 ≥ 门槛时，换购商品按活动价 */
    public function addOnPurchasePrice(int $campaignId, int $skuId, int $orderBaseCents): ?array
    {
        if (! $this->features->on('coupon')) {
            return null;
        }
        $c = $this->activeCampaign($campaignId, ['ADD_ON_PURCHASE']);
        if ($c === null) {
            return null;
        }
        $rules = Clock::decode($c->rules);
        if ($orderBaseCents < (int) ($rules['threshold_cents'] ?? 0)) {
            return null;
        }
        $item = DB::table('mkc_campaign_items')->where('campaign_id', $campaignId)->where('sku_id', $skuId)->first();

        return $item === null || $item->promo_price_cents === null ? null : ['campaign_id' => $campaignId, 'price_cents' => (int) $item->promo_price_cents, 'bearer' => (string) $c->bearer];
    }

    /**
     * 券与满减：在定价后的行上分摊优惠（按行实付占比，尾差给最后一行），写回每行 coupon_cents、pay_cents、platform_borne_cents。
     * 只作用于实付 > 0 的行；满减每件商品只享受一个活动、自动选最划算的；券由买家指定（每单最多 1 张平台券 + 1 张伙伴券）。
     *
     * @return array{lines: list<array>, applied: list<array>}
     */
    public function applyOrderPromos(array $lines, int $companyId, array $couponNos = []): array
    {
        $applied = [];
        if (! $this->features->on('coupon')) {
            if ($couponNos !== []) {
                throw MarketException::featureDisabled('coupon');
            }

            return ['lines' => $lines, 'applied' => []];
        }
        // 满减：一件商品只享受一个满减活动，每轮挑最划算的；预算用完的活动跳过
        $cands = $this->activeCampaigns(['FULL_REDUCTION']);
        $taken = [];
        while ($cands !== []) {
            $best = null;
            foreach ($cands as $k => $c) {
                $rules = Clock::decode($c->rules);
                $idx = array_values(array_filter($this->eligible($lines, (array) ($rules['scope'] ?? [])), fn ($i) => ! isset($taken[$i])));
                $base = array_sum(array_map(fn ($i) => (int) $lines[$i]['pay_cents'], $idx));
                $off = 0;
                foreach ((array) ($rules['tiers'] ?? []) as $tier) {
                    if ($base >= (int) ($tier['threshold_cents'] ?? PHP_INT_MAX)) {
                        $off = max($off, (int) ($tier['off_cents'] ?? 0));
                    }
                }
                $off = $this->keepOneCent($lines, min($off, $base));
                if ($off > 0 && $off <= $this->budgetLeft($c) && ($best === null || $off > $best['off'])) {
                    $best = ['k' => $k, 'c' => $c, 'idx' => $idx, 'off' => $off];
                }
            }
            if ($best === null) {
                break;
            }
            $lines = $this->spread($lines, $best['idx'], $best['off'], (string) $best['c']->bearer);
            $applied[] = ['campaign_id' => (int) $best['c']->id, 'kind' => 'FULL_REDUCTION', 'off_cents' => $best['off'], 'bearer' => $best['c']->bearer];
            foreach ($best['idx'] as $i) {
                $taken[$i] = true;
            }
            unset($cands[$best['k']]);
        }
        $usedBearer = [];
        foreach (array_unique($couponNos) as $no) {
            $coupon = DB::table('mkc_coupons')->where('coupon_no', (string) $no)->first();
            if ($coupon === null || (int) $coupon->company_id !== $companyId) {
                throw MarketException::validation(['coupon_nos' => ['优惠券不存在']]);
            }
            $r = $this->couponOff($coupon, $lines);
            $bearer = (string) $r['campaign']->bearer;
            if (isset($usedBearer[$bearer])) {
                throw MarketException::validation(['coupon_nos' => ['每单最多用 1 张平台券和 1 张商家券']]);
            }
            if ($r['off'] > 0) {
                $lines = $this->spread($lines, $r['idx'], $r['off'], $bearer);
                $usedBearer[$bearer] = true;
                $applied[] = ['campaign_id' => (int) $r['campaign']->id, 'kind' => 'COUPON', 'coupon_no' => (string) $no, 'coupon_id' => (int) $coupon->id, 'off_cents' => $r['off'], 'bearer' => $bearer];
            }
        }

        return ['lines' => $lines, 'applied' => $applied];
    }

    /**
     * 这张确认单上，本企业每张未用的券能不能用、能减多少（只给页面展示；下单时仍按 applyOrderPromos 重算）。
     *
     * @param  list<array>  $lines  定价后的行（已用券的会先还原）
     * @return list<array{coupon_no:string, name:string, bearer:string, valid_to:?string, usable:bool, off_cents:int, reason:?string}>
     */
    public function options(int $companyId, array $lines): array
    {
        if (! $this->features->on('coupon')) {
            return [];
        }
        foreach ($lines as &$l) {
            $l['coupon_cents'] = 0;
            $l['pay_cents'] = max(0, (int) $l['alloc_cents'] - (int) $l['owned_deduct_cents']);
        }
        unset($l);
        $lines = $this->applyOrderPromos($lines, $companyId)['lines'];
        $out = [];
        $rows = DB::table('mkc_coupons as c')->join('mkc_campaigns as m', 'm.id', '=', 'c.campaign_id')->where('c.company_id', $companyId)->where('c.status', 'UNUSED')
            ->orderBy('c.id')->limit(50)->get(['c.*', 'm.name as campaign_name', 'm.bearer as campaign_bearer']);
        foreach ($rows as $c) {
            $off = 0;
            $reason = null;
            try {
                $off = $this->couponOff($c, $lines)['off'];
                $reason = $off > 0 ? null : '这张订单用不上';
            } catch (MarketException $e) {
                $reason = (string) ($e->data['errors']['coupon_nos'][0] ?? $e->getMessage());
            }
            $out[] = ['coupon_no' => (string) $c->coupon_no, 'name' => (string) $c->campaign_name, 'bearer' => (string) $c->campaign_bearer, 'valid_to' => $c->valid_to,
                'usable' => $off > 0, 'off_cents' => $off, 'reason' => $reason];
        }

        return $out;
    }

    /**
     * 一张券在这些行上能减多少；不能用就抛 422 说明原因。
     * 活动正常结束（ENDED）后，已领的券到自己的有效期前仍可用；被取消（CANCELLED）的活动不行。
     *
     * @return array{campaign: object, idx: list<int>, off: int}
     */
    private function couponOff(object $coupon, array $lines): array
    {
        $fail = static fn (string $msg) => MarketException::validation(['coupon_nos' => [$msg]]);
        $now = Clock::ts();
        if ($coupon->status !== 'UNUSED' || ($coupon->valid_from && $coupon->valid_from > $now) || ($coupon->valid_to && $coupon->valid_to <= $now)) {
            throw $fail('优惠券「'.$coupon->coupon_no.'」不可用（已用、已过期或未生效）');
        }
        $c = DB::table('mkc_campaigns')->where('id', $coupon->campaign_id)->where('kind', 'COUPON')->whereIn('status', ['ACTIVE', 'ENDED'])->first() ?? throw $fail('优惠券活动已取消');
        $rules = Clock::decode($c->rules);
        $idx = $this->eligible($lines, (array) ($rules['scope'] ?? []));
        $base = array_sum(array_map(fn ($i) => (int) $lines[$i]['pay_cents'], $idx));
        if ($base <= 0) {
            throw $fail('优惠券「'.$coupon->coupon_no.'」不适用于这张订单里的商品');
        }
        if ($base < (int) ($rules['threshold_cents'] ?? 0)) {
            throw $fail('优惠券「'.$coupon->coupon_no.'」要满 ¥'.number_format((int) $rules['threshold_cents'] / 100, 2).' 才能用');
        }
        $off = ($rules['type'] ?? 'AMOUNT') === 'PERCENT' ? intdiv($base * (int) ($rules['value'] ?? 0), 100) : (int) ($rules['value'] ?? 0);
        if (isset($rules['max_off_cents'])) {
            $off = min($off, (int) $rules['max_off_cents']);
        }

        return ['campaign' => $c, 'idx' => $idx, 'off' => $this->keepOneCent($lines, max(0, min($off, $base)))];
    }

    /** 优惠不能把整单抵到 0：0 元单不进 billing，伙伴结算会找不到账单，所以至少留 1 分 */
    private function keepOneCent(array $lines, int $off): int
    {
        return max(0, min($off, array_sum(array_map(fn ($l) => (int) $l['pay_cents'], $lines)) - 1));
    }

    /** 活动还剩多少预算（已用 + 下单锁定都算）；没设预算 = 不限 */
    private function budgetLeft(object $c): int
    {
        if ($c->budget_cents === null) {
            return PHP_INT_MAX;
        }

        return (int) $c->budget_cents - (int) $c->used_cents - (int) DB::table('mkc_usages')->where('campaign_id', $c->id)->where('status', 'LOCKED')->sum('off_cents');
    }

    /** 下单时锁定（券 → LOCKED，记 mkc_usages）；同一张券被并发两单使用时只有一单成功 */
    public function lock(string $orderNo, array $applied, array $lines): void
    {
        foreach ($applied as $a) {
            if (! empty($a['coupon_id'])) {
                $n = DB::table('mkc_coupons')->where('id', $a['coupon_id'])->where('status', 'UNUSED')->update(['status' => 'LOCKED', 'order_no' => $orderNo, 'off_cents' => $a['off_cents'], 'updated_at' => now()]);
                if ($n !== 1) {
                    throw MarketException::priceChanged(['coupon' => $a['coupon_no'] ?? null, 'reason' => '优惠券已被使用']);
                }
            } else {
                $c = DB::table('mkc_campaigns')->where('id', $a['campaign_id'])->lockForUpdate()->first();
                if ($c !== null && (int) $a['off_cents'] > $this->budgetLeft($c)) {
                    throw MarketException::priceChanged(['campaign_id' => (int) $a['campaign_id'], 'reason' => '活动预算已用完']);
                }
            }
            DB::table('mkc_usages')->insertOrIgnore(['campaign_id' => $a['campaign_id'], 'order_no' => $orderNo, 'coupon_id' => $a['coupon_id'] ?? null, 'line_no' => null,
                'off_cents' => $a['off_cents'], 'bearer' => $a['bearer'], 'status' => 'LOCKED', 'created_at' => now(), 'updated_at' => now()]);
        }
        // 限时折扣按行记占用（库存在支付时扣）
        foreach ($lines as $l) {
            if (! empty($l['campaign_id'])) {
                DB::table('mkc_usages')->insertOrIgnore(['campaign_id' => $l['campaign_id'], 'order_no' => $orderNo, 'coupon_id' => null, 'line_no' => $l['line_no'],
                    'off_cents' => max(0, (int) $l['list_price_cents'] * (int) $l['qty'] - (int) $l['promo_price_cents'] * (int) $l['qty']), 'bearer' => $l['discount_bearer'] ?? 'PLATFORM',
                    'status' => 'LOCKED', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->deals->lock($orderNo, $lines); // 专属报价一份只能下一单
    }

    /** 支付成功：券 USED、限时折扣扣库存、活动累计已用预算 */
    public function commit(string $orderNo): void
    {
        DB::table('mkc_coupons')->where('order_no', $orderNo)->where('status', 'LOCKED')->update(['status' => 'USED', 'used_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('mkc_usages')->where('order_no', $orderNo)->where('status', 'LOCKED')->get() as $u) {
            DB::table('mkc_usages')->where('id', $u->id)->update(['status' => 'USED', 'updated_at' => now()]);
            DB::table('mkc_campaigns')->where('id', $u->campaign_id)->update(['used_cents' => DB::raw('used_cents + '.(int) $u->off_cents), 'updated_at' => now()]);
            if ($u->line_no !== null) {
                $sku = DB::table('mkt_order_lines')->where('order_no', $orderNo)->where('line_no', $u->line_no)->value('sku_id');
                DB::table('mkc_campaign_items')->where('campaign_id', $u->campaign_id)->where('sku_id', $sku)->update(['sold' => DB::raw('sold + 1'), 'updated_at' => now()]);
            }
        }
        $this->deals->commit($orderNo);
    }

    /** 关单：券退回 UNUSED */
    public function release(string $orderNo): void
    {
        DB::table('mkc_coupons')->where('order_no', $orderNo)->where('status', 'LOCKED')->update(['status' => 'UNUSED', 'order_no' => null, 'off_cents' => 0, 'updated_at' => now()]);
        DB::table('mkc_usages')->where('order_no', $orderNo)->where('status', 'LOCKED')->update(['status' => 'RELEASED', 'updated_at' => now()]);
        $this->deals->release($orderNo);
    }

    /**
     * 整单退款后归还（PromoServiceProvider 监听 trade.refund.result）：券还在有效期内 → UNUSED，过了 → EXPIRED；活动已用金额减回去。
     * 部分退款不还。幂等：逐条用量 USED → REFUNDED 条件更新，重复事件不会多还。
     */
    public function giveBack(string $orderNo): void
    {
        DB::transaction(function () use ($orderNo) {
            foreach (DB::table('mkc_usages')->where('order_no', $orderNo)->where('status', 'USED')->whereNull('line_no')->orderBy('id')->get() as $u) {
                if (DB::table('mkc_usages')->where('id', $u->id)->where('status', 'USED')->update(['status' => 'REFUNDED', 'updated_at' => now()]) !== 1) {
                    continue;
                }
                DB::table('mkc_campaigns')->where('id', $u->campaign_id)->where('used_cents', '>=', (int) $u->off_cents)
                    ->update(['used_cents' => DB::raw('used_cents - '.(int) $u->off_cents), 'updated_at' => now()]);
                if ($u->coupon_id === null) {
                    continue;
                }
                $coupon = DB::table('mkc_coupons')->where('id', $u->coupon_id)->first();
                $expired = $coupon !== null && $coupon->valid_to !== null && $coupon->valid_to <= Clock::ts();
                DB::table('mkc_coupons')->where('id', $u->coupon_id)->where('order_no', $orderNo)->where('status', 'USED')
                    ->update(['status' => $expired ? 'EXPIRED' : 'UNUSED', 'order_no' => null, 'off_cents' => 0, 'used_at' => null, 'updated_at' => now()]);
            }
        });
    }

    /** 领券（企业端）：每企业限领、总量限制 */
    public function claim(int $campaignId, int $companyId, int $userId): array
    {
        if (! $this->features->on('coupon')) {
            throw MarketException::featureDisabled('coupon');
        }

        return DB::transaction(function () use ($campaignId, $companyId, $userId) {
            $c = DB::table('mkc_campaigns')->where('id', $campaignId)->lockForUpdate()->first();
            if ($c === null || $c->kind !== 'COUPON' || $c->status !== 'ACTIVE' || ($c->starts_at && $c->starts_at > Clock::ts()) || ($c->ends_at && $c->ends_at <= Clock::ts())) {
                throw MarketException::stateConflict($c->status ?? 'NONE', ['ACTIVE'], '券活动不可领');
            }
            $rules = Clock::decode($c->rules);
            $mine = DB::table('mkc_coupons')->where('campaign_id', $campaignId)->where('company_id', $companyId)->count();
            if ($mine >= max(1, (int) ($rules['per_company_limit'] ?? 1))) {
                throw MarketException::duplicate('已领过');
            }
            if (isset($rules['total']) && (int) $c->issued >= (int) $rules['total']) {
                throw MarketException::stateConflict('EXHAUSTED', [], '券已领完');
            }
            if ($c->budget_cents !== null) {
                // 已领未用的券按最大面额占预算，发出去的券都兑得了
                $face = PromoRules::maxOff($rules) ?? 0;
                $open = DB::table('mkc_coupons')->where('campaign_id', $campaignId)->where('status', 'UNUSED')->count();
                if ($this->budgetLeft($c) < max(1, $face * ($open + 1))) {
                    throw MarketException::stateConflict('BUDGET_USED_UP', [], '券已领完');
                }
            }
            $now = Clock::now();
            $to = isset($rules['valid_days']) ? $now->addDays((int) $rules['valid_days']) : Clock::parse($c->ends_at);
            $no = 'CP'.$now->format('ymd').strtoupper(bin2hex(random_bytes(5)));
            DB::table('mkc_coupons')->insert(['coupon_no' => $no, 'campaign_id' => $campaignId, 'company_id' => $companyId, 'claimed_by' => $userId, 'status' => 'UNUSED',
                'valid_from' => Clock::ts($now), 'valid_to' => $to?->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('mkc_campaigns')->where('id', $campaignId)->update(['issued' => DB::raw('issued + 1'), 'updated_at' => now()]);

            return ['coupon_no' => $no, 'valid_to' => $to?->format('Y-m-d H:i:s')];
        });
    }

    /** 活动到期：ACTIVE → ENDED；过期券 → EXPIRED（market:promo-sweep 每分钟） */
    public function sweep(): array
    {
        $now = Clock::ts();
        $ended = DB::table('mkc_campaigns')->where('status', 'ACTIVE')->whereNotNull('ends_at')->where('ends_at', '<=', $now)->update(['status' => 'ENDED', 'updated_at' => now()]);
        $expired = DB::table('mkc_coupons')->where('status', 'UNUSED')->whereNotNull('valid_to')->where('valid_to', '<=', $now)->update(['status' => 'EXPIRED', 'updated_at' => now()]);

        return ['ended' => $ended, 'expired' => $expired];
    }

    private function activeCampaign(int $id, array $kinds): ?object
    {
        $now = Clock::ts();

        return DB::table('mkc_campaigns')->where('id', $id)->whereIn('kind', $kinds)->where('status', 'ACTIVE')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->first();
    }

    private function activeCampaigns(array $kinds): array
    {
        $now = Clock::ts();

        return DB::table('mkc_campaigns')->whereIn('kind', $kinds)->where('status', 'ACTIVE')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->orderBy('id')->get()->all();
    }

    /** @return list<int> 适用的行下标 */
    private function eligible(array $lines, array $scope): array
    {
        $out = [];
        // 专属报价已经谈好价，升档补差按天折算：都不再参加券和满减
        $private = DB::table('mkt_skus')->whereIn('id', array_map(fn ($l) => (int) $l['sku_id'], $lines))->whereNotNull('private_company_id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        foreach ($lines as $i => $l) {
            if ((int) $l['pay_cents'] <= 0 || isset($l['fixed_amount_cents']) || in_array((int) $l['sku_id'], $private, true)) {
                continue;
            }
            if (! empty($scope['product_ids']) && ! in_array((int) $l['product_id'], array_map('intval', $scope['product_ids']), true)
                && ! in_array((int) ($l['bundle_product_id'] ?? 0), array_map('intval', $scope['product_ids']), true)) {
                continue;
            }
            if (isset($scope['owner_partner_id']) && (int) $l['owner_partner_id'] !== (int) $scope['owner_partner_id']) {
                continue;
            }
            if (! empty($scope['category_ids']) && ! DB::table('mkt_product_categories')->where('product_id', $l['product_id'])->whereIn('category_id', $scope['category_ids'])->exists()) {
                continue;
            }
            $out[] = $i;
        }

        return $out;
    }

    /** 按实付占比分摊 off，尾差给最后一行 */
    private function spread(array $lines, array $idx, int $off, string $bearer): array
    {
        $base = array_sum(array_map(fn ($i) => (int) $lines[$i]['pay_cents'], $idx));
        if ($base <= 0 || $off <= 0) {
            return $lines;
        }
        $left = $off;
        $last = end($idx);
        foreach ($idx as $i) {
            $part = $i === $last ? $left : intdiv($off * (int) $lines[$i]['pay_cents'], $base);
            $part = min($part, (int) $lines[$i]['pay_cents']);
            $left -= $part;
            $lines[$i]['coupon_cents'] = (int) ($lines[$i]['coupon_cents'] ?? 0) + $part;
            $lines[$i]['pay_cents'] = (int) $lines[$i]['pay_cents'] - $part;
            if ($bearer === 'PLATFORM') {
                $lines[$i]['platform_borne_cents'] = (int) ($lines[$i]['platform_borne_cents'] ?? 0) + $part;
            }
        }

        return $lines;
    }
}
