<?php

namespace App\Billing;

use App\Billing\Commission\CommissionService;
use App\Billing\Market\EditionGiftService;
use App\Billing\Market\MarketOrderService;
use App\Billing\Partner\PartnerOrderService;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 套餐 / 资源包订单退款（S13-5）。
 *
 * 钱：借 平台收入 贷 企业现金（退到企业余额，和市场订单、伙伴年费退款同一口径）。要把余额打回银行另走「原路退款」
 * （FinanceService::requestRefund 不带订单号）。只退现金付的部分，赠送金不退（D6）；已安装的赠品按目录价扣（K8）。
 *
 * 已用掉的部分（沿用 product/02 的日价口径，和升级抵扣同一条算法）：
 *   套餐：实付现金 × 剩余时长 / 这一单覆盖的时长；资源包：实付现金 × 剩余量 / 总量（存量类没有「用量」，按剩余时长）。
 *   这个数只作为「建议退款额」给财务看，上限仍是实付现金 − 赠品扣减 − 已退。
 *
 * 权益：累计退款达到「还没用掉的实付」就收回（REVOKE），不到就只退差价、权益不动（KEEP）。能自动收回的只有：
 *   资源包；当前生效的新购 / 已生效的降级（回免费版）；最后一次续费（到期日退回续费前，已经进入续费段就回免费版）；还没生效的降级。
 * 其他（升级、后面又叠了别的订单、用过套餐券、平台改过套餐）没有规则：不自动处理，提示财务先人工处理，
 * 带 entitlement_handled 才能提交，记成 MANUAL。
 *
 * 锁顺序和付款一致：订阅 → 订单 → 退款单 → 钱包。
 */
class OrderRefundService
{
    private const EDITION_TYPES = ['NEW', 'RENEW', 'UPGRADE', 'DOWNGRADE'];

    public function __construct(
        private readonly WalletService $wallets,
        private readonly SubscriptionService $subscriptions,
        private readonly Catalog $catalog,
        private readonly EditionGiftService $gifts,
        private readonly CommissionService $commission,
    ) {}

    /** 发起前给财务看：能退多少、没用掉多少、权益会怎么处理 @return array<string, mixed> */
    public function preview(int $companyId, string $orderNo): array
    {
        $o = $this->order($companyId, $orderNo, false);
        $sub = DB::table('subscriptions')->where('company_id', $companyId)->first();
        $q = $this->limits($o, $this->gifts->refundDeduction($o));
        $plan = $this->plan($o, $sub);

        return $this->describe($o, $q, $plan);
    }

    /** @return object 退款单 */
    public function request(int $companyId, string $orderNo, int $amount, string $reason, int $operator, bool $handled): object
    {
        // 赠品扣减要问 market：放在事务外，不在持锁时等网络
        $gift = $this->gifts->refundDeduction($this->order($companyId, $orderNo, false));
        $no = Ids::make('RF');
        DB::transaction(function () use ($companyId, $orderNo, $amount, $reason, $operator, $handled, $gift, $no): void {
            $sub = $this->lockSub($companyId);
            $o = $this->order($companyId, $orderNo, true);
            if (DB::table('refunds')->where('order_no', $orderNo)->where('company_id', $companyId)->where('status', 'PENDING')->exists()) {
                throw BillingException::conflict('REFUND_IN_REVIEW', '这张订单已有一笔退款在等审核，请先处理那一笔', ['order_no' => $orderNo]);
            }
            $q = $this->limits($o, $gift);
            if ($amount > $q['refundable_cents']) {
                throw BillingException::conflict('REFUND_EXCEEDS_PAID', '退款金额超过这张订单还能退的现金', ['order_no' => $orderNo] + $q);
            }
            $plan = $this->plan($o, $sub);
            $action = $this->action($plan, $q, $amount);
            if ($action === 'MANUAL' && ! $handled) {
                throw BillingException::conflict('REFUND_ENTITLEMENT_MANUAL', '这张订单的套餐不能自动收回：'.$plan['why'].'。请先人工处理套餐，再勾选「套餐已人工处理」提交', $this->describe($o, $q, $plan));
            }
            DB::table('refunds')->insert([
                'refund_no' => $no, 'company_id' => $companyId, 'amount_cents' => $amount, 'channel' => 'BALANCE', 'kind' => 'ORDER',
                'recharge_no' => null, 'order_no' => $orderNo, 'reason' => mb_substr($reason, 0, 255), 'status' => 'PENDING',
                'requested_by' => $operator, 'gift_deduct_cents' => $gift, 'unused_cents' => $plan['unused'],
                'entitlement_action' => $action, 'entitlement_note' => mb_substr($this->note($action, $plan), 0, 255),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return DB::table('refunds')->where('refund_no', $no)->first();
    }

    /** 通过：在同一个事务里退钱、收回权益、改订单状态、冲佣金。调用方已经做过双人判断 */
    public function approve(object $peek, int $operator, ?string $note, callable $assertReviewer): object
    {
        $companyId = (int) $peek->company_id;

        return DB::transaction(function () use ($peek, $companyId, $operator, $note, $assertReviewer): object {
            $sub = $this->lockSub($companyId);
            $o = $this->order($companyId, (string) $peek->order_no, true);
            $f = DB::table('refunds')->where('id', $peek->id)->lockForUpdate()->first();
            $assertReviewer($f);
            $amt = (int) $f->amount_cents;
            $q = $this->limits($o, (int) $f->gift_deduct_cents, (int) $f->id);
            if ($amt > $q['refundable_cents']) {
                throw BillingException::conflict('REFUND_EXCEEDS_PAID', '退款金额超过这张订单还能退的现金，请驳回后重新发起', ['order_no' => $o->order_no] + $q);
            }
            $action = (string) $f->entitlement_action;
            $plan = $this->plan($o, $sub);
            if ($action === 'REVOKE') {
                if ($plan['do'] === 'MANUAL') {
                    throw BillingException::conflict('REFUND_ENTITLEMENT_CHANGED', '发起之后套餐有变化，不能再自动收回：'.$plan['why'].'。请驳回后重新发起', ['order_no' => $o->order_no]);
                }
                $this->revoke($o, $sub, $plan, $operator);
                $this->pointsBack($o, (string) $f->refund_no, null);
            } elseif ($o->type === 'PACK') {
                // 资源包只退一部分钱：点数包按退款占实付的比例收回还没用的点（复测 L10）；其他资源包照旧不动
                $this->pointsBack($o, (string) $f->refund_no, $amt);
            } else {
                $this->shrinkPeriod($o, $amt);
            }
            $this->wallets->post($companyId, 'ORDER_REFUND', $f->refund_no, 'order-refund:'.$f->refund_no, [
                [Accounts::REVENUE, 'D', $amt],
                [Accounts::CASH, 'C', $amt],
            ], '订单退款 '.$o->order_no, $operator);
            $this->commission->onRefund('order:'.$o->order_no, $amt, 'refund:'.$f->refund_no);
            $refunded = (int) $o->refunded_cents + $amt;
            DB::table('orders')->where('id', $o->id)->update([
                'refunded_cents' => $refunded, 'updated_at' => now(),
                // 权益收回了（自动或人工），或者能退的现金全退了，这张订单就结束；只退差价的仍是已支付
                'status' => in_array($action, ['REVOKE', 'MANUAL'], true) || $amt >= $q['refundable_cents'] ? 'REFUNDED' : 'PAID',
            ]);
            DB::table('refunds')->where('id', $f->id)->update([
                'status' => 'APPROVED', 'reviewed_by' => $operator, 'reviewed_at' => now(), 'review_note' => $note, 'updated_at' => now(),
            ]);

            return DB::table('refunds')->where('id', $f->id)->first();
        });
    }

    private function lockSub(int $companyId): ?object
    {
        // 先推进到期 / 待生效降级，再锁；没有订阅行的企业不会有套餐订单
        $sub = DB::table('subscriptions')->where('company_id', $companyId)->lockForUpdate()->first();
        if ($sub !== null && $this->subscriptions->needsAdvance($sub)) {
            $sub = $this->subscriptions->advance($companyId);
        }

        return $sub;
    }

    private function order(int $companyId, string $orderNo, bool $lock): object
    {
        $q = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId);
        $o = ($lock ? $q->lockForUpdate() : $q)->first();
        if ($o !== null && MarketOrderService::isMarketType($o->type)) {
            // 市场订单只走原路退款（product/15 MH3：由市场售后发起，按行退回原支付来源）
            throw BillingException::conflict('USE_MARKET_REFUND', '应用市场订单请在市场售后发起退款（原路退回）', ['order_no' => $orderNo]);
        }
        if ($o !== null && PartnerOrderService::isPartnerType($o->type)) {
            throw BillingException::conflict('USE_PARTNER_REFUND', '伙伴年费、钱包充值和违约账单请在合作伙伴中心处理退款', ['order_no' => $orderNo]);
        }
        if ($o !== null && $o->status === 'REFUNDED') {
            throw BillingException::conflict('ORDER_REFUNDED', '这张订单已经退过款', ['order_no' => $orderNo, 'refunded_cents' => (int) $o->refunded_cents]);
        }
        if ($o === null || $o->status !== 'PAID') {
            throw BillingException::notFound('原订单不存在或未支付');
        }

        return $o;
    }

    /** @return array{paid_cents:int, gift_deduct_cents:int, refunded_cents:int, refundable_cents:int} */
    private function limits(object $o, int $gift, int $exceptId = 0): array
    {
        // 旧口径（PAYOUT + 订单号）退过的也算：那些钱已经出去了
        $used = (int) DB::table('refunds')->where('order_no', $o->order_no)->where('company_id', $o->company_id)->where('id', '<>', $exceptId)
            ->whereIn('status', ['PENDING', 'PROCESSING', 'APPROVED'])->sum('amount_cents');
        $paid = (int) $o->paid_cash_cents;

        return ['paid_cents' => $paid, 'gift_deduct_cents' => $gift, 'refunded_cents' => $used, 'refundable_cents' => max(0, $paid - $gift - $used)];
    }

    /**
     * 这张订单的权益现在能怎么收。
     *
     * @return array{do:string, unused:int, why:string, period?:object|null}
     */
    private function plan(object $o, ?object $sub): array
    {
        $cash = (int) $o->paid_cash_cents;
        $now = now();
        if ($o->type === 'PACK') {
            $packs = DB::table('pack_instances')->where('order_no', $o->order_no)->where('source', 'ORDER')->get();
            $flow = ($packs->isEmpty() ? null : $this->catalog->meter((string) $packs[0]->meter_key)?->type) === 'FLOW';
            $total = $left = 0;
            foreach ($packs as $p) {
                if ($flow) {
                    $total += (int) $p->total;
                    $left += $p->expires_at !== null && Carbon::parse($p->expires_at)->lte($now) ? 0 : max(0, (int) $p->total - (int) $p->used);
                } else {
                    [$l, $t] = $this->span($p->starts_at, $p->expires_at);
                    $left += $l;
                    $total += $t;
                }
            }
            if ($left <= 0) {
                return ['do' => 'GONE', 'unused' => 0, 'why' => '资源包已经用完或过期'];
            }

            return ['do' => 'PACK', 'unused' => intdiv($cash * $left, max(1, $total)), 'why' => ''];
        }
        if (! in_array($o->type, self::EDITION_TYPES, true) || $sub === null) {
            return ['do' => 'MANUAL', 'unused' => 0, 'why' => '没有这类订单的收回规则'];
        }
        $p = DB::table('subscription_periods')->where('company_id', $o->company_id)->where('order_no', $o->order_no)->orderByDesc('id')->first();
        if ($p === null) {
            return ['do' => 'MANUAL', 'unused' => 0, 'why' => '找不到这张订单对应的有效期记录'];
        }
        [$left, $total] = $this->span($p->starts_at, $p->ends_at);
        $unused = intdiv($cash * $left, max(1, $total));
        $x = ['unused' => $unused, 'period' => $p];
        if ($p->voided_at !== null) {
            if (in_array($p->void_reason, ['FALLBACK_FREE', 'ORDER_NEW'], true)) {
                return ['do' => 'GONE', 'unused' => 0, 'why' => '这张订单买的套餐已经结束'] + $x;
            }

            return ['do' => 'MANUAL', 'why' => $p->void_reason === 'ORDER_UPGRADE' ? '这张订单的剩余价值已经折进后来的升级订单' : '平台后来改过这家企业的套餐'] + $x;
        }
        if ($sub->pending_order_no === $o->order_no) {
            return ['do' => 'PENDING', 'why' => ''] + $x;
        }
        if ($left <= 0 && $sub->last_order_no !== $o->order_no) {
            return ['do' => 'GONE', 'why' => '这张订单买的时间已经用完'] + $x;
        }
        $manual = match (true) {
            $o->type === 'UPGRADE' => '升级订单里含有原版本的抵扣，没有自动退回原版本的规则',
            $sub->last_order_no !== $o->order_no => '后面还有别的套餐订单，请从最后一张开始退',
            ! empty($sub->pending_edition_code) => '还有一笔到期后生效的降级，请先处理那一笔',
            ! in_array((string) $sub->source, ['ORDER', 'DOWNGRADE'], true) || (bool) $sub->is_trial => '当前套餐不是这张订单买来的',
            $sub->expires_at === null || ! Carbon::parse($sub->expires_at)->equalTo(Carbon::parse($p->ends_at)) => '到期日被套餐券或平台调整过',
            default => '',
        };
        if ($manual !== '') {
            return ['do' => 'MANUAL', 'why' => $manual] + $x;
        }

        return ['do' => $o->type === 'RENEW' && Carbon::parse($p->starts_at)->gt($now) ? 'ROLLBACK' : 'FREE', 'why' => ''] + $x;
    }

    /** @return array{0:int, 1:int} [剩余秒数, 总秒数] */
    private function span(mixed $from, mixed $to): array
    {
        if ($to === null) {
            return [1, 1];
        }
        $start = Carbon::parse($from ?? now());
        $end = Carbon::parse($to);
        $total = max(1, (int) $start->diffInSeconds($end, false));

        return [min($total, max(0, (int) $start->copy()->max(now())->diffInSeconds($end, false))), $total];
    }

    /** @param array{do:string, unused:int} $plan @param array<string, int> $q */
    private function action(array $plan, array $q, int $amount): string
    {
        if ($plan['do'] === 'GONE') {
            return 'GONE';
        }
        // 累计退到「没用掉的实付」（或者能退的全退了）才收权益；不到就是退差价，权益不动
        $full = $amount >= $q['refundable_cents'] || $q['refunded_cents'] + $amount >= $plan['unused'];

        return ! $full ? 'KEEP' : ($plan['do'] === 'MANUAL' ? 'MANUAL' : 'REVOKE');
    }

    /** @param array{do:string, why:string} $plan */
    private function note(string $action, array $plan): string
    {
        return match ($action) {
            'GONE' => $plan['why'].'，没有可收回的权益',
            'KEEP' => '只退差价，套餐 / 资源包不动',
            'MANUAL' => '不自动处理（'.$plan['why'].'），已由财务确认人工处理',
            default => ['PACK' => '通过后资源包剩余量作废', 'PENDING' => '通过后取消还没生效的降级', 'ROLLBACK' => '通过后到期日退回续费之前', 'FREE' => '通过后立即回到免费版'][$plan['do']] ?? '',
        };
    }

    private function revoke(object $o, ?object $sub, array $plan, int $operator): void
    {
        $no = (string) $o->order_no;
        switch ($plan['do']) {
            case 'PACK':
                DB::table('pack_instances')->where('order_no', $no)->where('source', 'ORDER')
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->update(['expires_at' => now(), 'updated_at' => now()]);
                break;
            case 'PENDING':
                $this->subscriptions->apply($sub, [], 'ORDER_REFUND', $no, $operator, '订单退款：取消待生效的降级');
                $this->voidOrderPeriod($no);
                break;
            case 'ROLLBACK':
                $this->voidOrderPeriod($no);
                $prev = DB::table('subscription_periods')->where('company_id', $o->company_id)->whereNull('voided_at')
                    ->where('ends_at', $plan['period']->starts_at)->orderByDesc('id')->value('order_no');
                $end = Carbon::parse($plan['period']->starts_at);
                $cycle = $prev !== null ? DB::table('orders')->where('order_no', $prev)->value('cycle') : null;
                $this->subscriptions->apply($sub, [
                    'expires_at' => $end, 'grace_ends_at' => $end->copy()->addDays((int) config('billing.grace_days')),
                    'last_order_no' => $prev, 'cycle' => $cycle ?? $sub->cycle,
                ], 'ORDER_REFUND', $no, $operator, '订单退款：到期日退回续费之前');
                break;
            case 'FREE':
                $this->subscriptions->refundToFree($sub, $no, $operator);
                break;
        }
    }

    private function voidOrderPeriod(string $orderNo): void
    {
        DB::table('subscription_periods')->where('order_no', $orderNo)->whereNull('voided_at')
            ->update(['voided_at' => now(), 'void_reason' => 'ORDER_REFUND', 'updated_at' => now()]);
    }

    /** 权益不动但钱退了：这一段的实付相应减少，免得以后升级又把退掉的钱抵扣一遍 */
    /**
     * 点数包退款收回点数：$amount = null 表示整单收回（包已在 revoke 里作废，这里只记流水）；
     * 否则按 退款额 ÷ 实付现金 × 包总点数 收回，最多收回还没用的。流水记 REFUND（负数），按退款单幂等。
     */
    private function pointsBack(object $o, string $refundNo, ?int $amount): void
    {
        $packs = DB::table('pack_instances')->where('order_no', $o->order_no)->where('source', 'ORDER')
            ->where('meter_key', \App\Billing\Points\PointsMode::METER)->lockForUpdate()->get();
        foreach ($packs as $p) {
            $left = max(0, (int) $p->total - (int) $p->used);
            if ($amount === null) {
                $back = $left;
            } else {
                $cash = max(1, (int) $o->paid_cash_cents);
                $back = min($left, intdiv((int) $p->total * $amount, $cash));
                if ($back > 0) {
                    DB::table('pack_instances')->where('id', $p->id)->update(['total' => (int) $p->total - $back, 'updated_at' => now()]);
                }
            }
            if ($back > 0) {
                \App\Billing\Points\PointEvents::record([
                    'company_id' => (int) $p->company_id, 'kind' => 'REFUND', 'points' => -$back, 'order_no' => $o->order_no, 'service' => 'billing',
                    'description' => '订单退款，收回没用的 '.$back.' 点', 'idempotency_key' => 'refund:'.$refundNo.':'.$p->id,
                ]);
            }
        }
    }

    private function shrinkPeriod(object $o, int $amount): void
    {
        $own = DB::table('subscription_periods')->where('order_no', $o->order_no)->where('company_id', $o->company_id)->orderByDesc('id')->first();
        if ($own !== null && $own->void_reason === 'ORDER_UPGRADE') {
            // 剩余价值已经折进后来的升级那一段
            $own = DB::table('subscription_periods')->where('company_id', $o->company_id)->whereNull('voided_at')->where('id', '>', $own->id)->orderBy('id')->first();
        }
        if ($own !== null && $own->voided_at === null) {
            DB::table('subscription_periods')->where('id', $own->id)->update(['paid_cents' => max(0, (int) $own->paid_cents - $amount), 'updated_at' => now()]);
        }
    }

    /** @return array<string, mixed> */
    private function describe(object $o, array $q, array $plan): array
    {
        return ['order_no' => $o->order_no, 'type' => $o->type] + $q + [
            // 建议退款额：没用掉的实付，扣掉已退的，不超过还能退的
            'unused_cents' => $plan['unused'], 'suggested_cents' => min($q['refundable_cents'], max(0, $plan['unused'] - $q['refunded_cents'])),
            'entitlement' => $plan['do'] === 'GONE' ? 'GONE' : ($plan['do'] === 'MANUAL' ? 'MANUAL' : 'REVOKE'),
            'entitlement_note' => $plan['do'] === 'MANUAL' ? '不能自动收回：'.$plan['why'] : $this->note($plan['do'] === 'GONE' ? 'GONE' : 'REVOKE', $plan),
        ];
    }
}
