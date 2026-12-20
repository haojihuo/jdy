<?php

namespace App\Billing;

use App\Billing\Market\EditionGiftService;
use App\Billing\Market\MarketOrderService;
use App\Billing\Market\MarketOutbox;
use App\Billing\Partner\PartnerCallbackService;
use App\Billing\Partner\PartnerOrderService;
use App\Billing\Partner\PenaltyService;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 报价、下单、余额支付、履约（§5.3、§4 生命周期）。金额一律服务端算，前端传来的价格一概不看（§6）。
 *
 * 类型：
 *   NEW       当前是免费版 / 试用 / 宽限期：买一个版本，从现在起算
 *   RENEW     同版本续费：从原到期日顺延（宽限期内也是）
 *   UPGRADE   升到更高版本：按剩余天数折算差价，立即生效，到期日不变
 *   DOWNGRADE 降到更低版本（含免费版）：本期到期后生效；付费版需要先付下一期的钱
 *   PACK      资源包：当前版本 ≥ BASIC（不含试用）才能买
 * 报价记下订阅的 revision；付款时订阅已经变了（比如别人刚续过费）就要求重新报价，免得按过时的折算收钱。
 */
class OrderService
{
    private const CYCLE_DAYS = ['MONTH' => 30, 'YEAR' => 365];

    public function __construct(
        private readonly Catalog $catalog,
        private readonly SubscriptionService $subscriptions,
        private readonly EntitlementService $entitlements,
        private readonly WalletService $wallets,
        private readonly CompanyRegistry $companies,
        private readonly PartnerOrderService $partnerOrders,
        private readonly PenaltyService $penalties,
        private readonly PartnerCallbackService $callbacks,
        private readonly MarketOrderService $marketOrders,
        private readonly EditionGiftService $editionGifts,
        private readonly MarketOutbox $marketOutbox,
    ) {}

    /**
     * @param  array<string, mixed>  $in  type, sku_code, cycle?, qty?
     * @return array<string, mixed>
     */
    public function quote(int $companyId, array $in, int $userId): array
    {
        if ($this->companies->isPlatform($companyId) || $this->companies->isBridge($companyId)) {
            throw BillingException::conflict('BILLING_EXEMPT', '这家企业不计费，不需要购买');
        }
        $type = strtoupper((string) $in['type']);
        $qty = max(1, (int) ($in['qty'] ?? 1));
        $sub = $this->subscriptions->current($companyId);
        $current = $this->catalog->editionOrFail((string) $sub->edition_code);
        $q = $type === 'PACK' ? $this->quotePack($sub, $current, $in, $qty) : $this->quoteEdition($sub, $current, $type, $in, $qty);
        if (! empty($in['coupon_id'])) {
            // 套餐券（product/13 H6）：续费 / 新购 / 升级到券上的版本时，付款后再顺延券上的月数（不改价）
            $coupon = $this->usableCoupon($companyId, (int) $in['coupon_id'], $type, (string) ($q['edition_code'] ?? ''), false);
            $q['breakdown']['coupon'] = ['id' => (int) $coupon->id, 'months' => (int) $coupon->months, 'edition_code' => $coupon->edition_code];
        }

        $quoteNo = Ids::make('QT');
        DB::table('quotes')->insert([
            'quote_no' => $quoteNo,
            'company_id' => $companyId,
            'type' => $type,
            'sku_code' => $q['sku_code'] ?? null,
            'pack_code' => $q['pack_code'] ?? null,
            'edition_code' => $q['edition_code'] ?? null,
            'cycle' => $q['cycle'] ?? null,
            'qty' => $qty,
            'months' => $q['months'] ?? 0,
            'list_cents' => $q['list_cents'],
            'credit_cents' => $q['credit_cents'],
            'payable_cents' => $q['payable_cents'],
            'breakdown' => json_encode($q['breakdown'], JSON_UNESCAPED_UNICODE),
            'basis_revision' => (int) $sub->revision,
            'expires_at' => now()->addMinutes((int) config('billing.quote_ttl_minutes')),
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->presentQuote(DB::table('quotes')->where('quote_no', $quoteNo)->first());
    }

    private function title(object $x): string
    {
        if (PartnerOrderService::isPartnerType($x->type ?? null)) {
            return $this->partnerOrders->title($x);
        }
        if (MarketOrderService::isMarketType($x->type ?? null)) {
            return $this->marketOrders->title($x);
        }
        $cycle = ['MONTH' => '月付', 'YEAR' => '年付'][$x->cycle ?? ''] ?? '';
        if ($x->type === 'PACK') {
            $p = $this->catalog->pack((string) $x->pack_code);

            return '资源包：'.($p->name ?? $x->pack_code).((int) $x->qty > 1 ? ' × '.$x->qty : '');
        }
        $name = $this->catalog->edition((string) $x->edition_code)?->name ?? $x->edition_code;
        $verb = ['NEW' => '开通', 'RENEW' => '续费', 'UPGRADE' => '升级到', 'DOWNGRADE' => '降级到'][$x->type] ?? '';

        return $verb.$name.($cycle !== '' && $x->type !== 'UPGRADE' ? '（'.$cycle.((int) $x->qty > 1 ? ' × '.$x->qty : '').'）' : '');
    }

    /** 金额明细行（页面直接列出来） @return list<array{label:string, amount_cents:int, note?:string|null}> */
    private function lines(object $x): array
    {
        if (PartnerOrderService::isPartnerType($x->type ?? null)) {
            return $this->partnerOrders->lines($x);
        }
        if (MarketOrderService::isMarketType($x->type ?? null)) {
            return $this->marketOrders->displayLines($x);
        }
        $lines = [['label' => $x->type === 'UPGRADE' ? '目标版本剩余期价值' : '原价', 'amount_cents' => (int) $x->list_cents]];
        if ((int) $x->credit_cents > 0) {
            $b = json_decode((string) $x->breakdown, true) ?: [];
            $lines[] = ['label' => '当前版本剩余期抵扣', 'amount_cents' => -(int) $x->credit_cents, 'note' => isset($b['remaining_days']) ? '剩余 '.$b['remaining_days'].' 天' : null];
        }
        $lines[] = ['label' => '应付', 'amount_cents' => (int) $x->payable_cents];

        return $lines;
    }

    /** @return array<string, mixed> */
    public function presentQuote(object $q): array
    {
        $b = json_decode((string) $q->breakdown, true) ?: [];

        return [
            'title' => $this->title($q),
            'amount_cents' => (int) $q->payable_cents,
            'original_cents' => (int) $q->list_cents,
            'lines' => $this->lines($q),
            'effective_at' => $b['effective_at'] ?? $b['starts_at'] ?? ($q->type === 'RENEW' ? ($b['from_expires_at'] ?? null) : now()->toIso8601String()),
            'note' => isset($b['coupon']) ? '付款后用套餐券再顺延 '.$b['coupon']['months'].' 个月' : match ($q->type) {
                'UPGRADE' => '升级立即生效，到期日不变',
                'DOWNGRADE' => '降级在本期到期后生效',
                'RENEW' => '从原到期日顺延',
                'PACK' => empty($b['expires_at']) ? null : '资源包有效期至 '.Carbon::parse($b['expires_at'])->timezone('Asia/Shanghai')->format('Y-m-d H:i'),
                default => null,
            },
            'quote_id' => $q->quote_no,
            'type' => $q->type,
            'sku_code' => $q->sku_code,
            'pack_code' => $q->pack_code,
            'edition_code' => $q->edition_code,
            'cycle' => $q->cycle,
            'qty' => (int) $q->qty,
            'list_cents' => (int) $q->list_cents,
            'credit_cents' => (int) $q->credit_cents,
            'payable_cents' => (int) $q->payable_cents,
            'breakdown' => json_decode((string) $q->breakdown, true),
            'expires_at' => Carbon::parse($q->expires_at)->toIso8601String(),
        ];
    }

    private function resolveSku(array $in): object
    {
        $code = strtoupper((string) ($in['sku_code'] ?? ''));
        $sku = $this->catalog->sku($code);
        if ($sku === null && isset($in['cycle'])) {
            // 也接受「版本 code + cycle」
            $sku = $this->catalog->skuFor($code, strtoupper((string) $in['cycle']));
        }
        if ($sku === null || (int) $sku->status !== 1) {
            throw BillingException::invalid('UNKNOWN_SKU', '没有这个价格（版本 / 周期）', ['sku_code' => $code]);
        }

        return $sku;
    }

    private function isPaidActive(object $sub, object $current): bool
    {
        return $sub->expires_at !== null && ! $sub->is_trial && $current->sellable && (int) $current->rank > 0;
    }

    /** @return array<string, mixed> */
    private function quoteEdition(object $sub, object $current, string $type, array $in, int $qty): array
    {
        if ($qty > 10) {
            throw BillingException::invalid('QTY_TOO_LARGE', '一次最多买 10 个周期');
        }
        if ($current->code === 'INTERNAL' || $current->code === 'SANDBOX') {
            throw BillingException::conflict('EDITION_NOT_CHANGEABLE', '内部无限版 / 沙箱版由平台指派，不能自助购买');
        }
        if ($type !== 'NEW' && $sub->pending_edition_code) {
            throw BillingException::conflict('PENDING_CHANGE_EXISTS', '已有一笔到期后生效的降级，到期前不能再改');
        }

        // 降级到免费版：不收钱，到期后生效
        $toFree = $type === 'DOWNGRADE' && in_array(strtoupper((string) ($in['sku_code'] ?? '')), ['FREE', 'FREE_FOREVER'], true);
        $sku = $toFree ? null : $this->resolveSku($in);
        $target = $this->catalog->editionOrFail($toFree ? 'FREE' : (string) $sku->edition_code);
        if (! $toFree && (! $target->sellable || (int) $target->status !== 1)) {
            throw BillingException::invalid('EDITION_NOT_FOR_SALE', '这个版本不对外售卖');
        }
        $months = $sku ? (int) $sku->months * $qty : 0;
        $price = $sku ? (int) $sku->price_cents * $qty : 0;
        $inGrace = $sub->status === 'GRACE';
        $base = [
            'sku_code' => $sku?->code, 'edition_code' => $target->code, 'cycle' => $sku?->cycle, 'months' => $months,
        ];

        switch ($type) {
            case 'NEW':
                if ($this->isPaidActive($sub, $current) && ! $inGrace) {
                    throw BillingException::conflict('USE_RENEW_OR_UPGRADE', '当前已是付费版本，请选择续费、升级或降级');
                }

                $start = $this->newStart($sub, $target);

                return $base + ['list_cents' => $price, 'credit_cents' => 0, 'payable_cents' => $price, 'breakdown' => [
                    'from' => $current->code, 'to' => $target->code, 'unit_price_cents' => (int) $sku->price_cents, 'qty' => $qty,
                    'starts_at' => $start->toIso8601String(), 'expires_at' => $start->copy()->addMonthsNoOverflow($months)->toIso8601String(),
                ]];

            case 'RENEW':
                if (! $this->isPaidActive($sub, $current) || $target->code !== $current->code) {
                    throw BillingException::conflict('RENEW_NOT_ALLOWED', '只能续当前的付费版本');
                }
                $from = Carbon::parse($sub->expires_at);

                return $base + ['list_cents' => $price, 'credit_cents' => 0, 'payable_cents' => $price, 'breakdown' => [
                    'edition' => $current->code, 'unit_price_cents' => (int) $sku->price_cents, 'qty' => $qty,
                    'from_expires_at' => $from->toIso8601String(), 'to_expires_at' => $from->copy()->addMonthsNoOverflow($months)->toIso8601String(),
                ]];

            case 'UPGRADE':
                if (! $this->isPaidActive($sub, $current) || $inGrace) {
                    throw BillingException::conflict('USE_NEW', '当前不是有效的付费版本，请直接购买（NEW）');
                }
                if ((int) $target->rank <= (int) $current->rank) {
                    throw BillingException::conflict('NOT_AN_UPGRADE', '目标版本不比当前高');
                }

                return $base + $this->proration($sub, $current, $target);

            case 'DOWNGRADE':
                if (! $this->isPaidActive($sub, $current)) {
                    throw BillingException::conflict('DOWNGRADE_NOT_ALLOWED', '当前不是付费版本');
                }
                if ((int) $target->rank >= (int) $current->rank) {
                    throw BillingException::conflict('NOT_A_DOWNGRADE', '目标版本不比当前低');
                }
                $effective = Carbon::parse($sub->expires_at);

                return $base + ['list_cents' => $price, 'credit_cents' => 0, 'payable_cents' => $price, 'breakdown' => [
                    'from' => $current->code, 'to' => $target->code, 'effective_at' => $effective->toIso8601String(),
                    'expires_at' => $months > 0 ? $effective->copy()->addMonthsNoOverflow($months)->toIso8601String() : null,
                    'unit_price_cents' => $sku ? (int) $sku->price_cents : 0, 'qty' => $qty,
                ]];
        }

        throw BillingException::invalid('UNKNOWN_QUOTE_TYPE', '报价类型只能是 NEW / RENEW / UPGRADE / DOWNGRADE / PACK');
    }

    /**
     * 升级折算（复核 P1-1）：
     *   目标版本剩余期价值 = 剩余天数 × 目标版本日单价（目标版本按当前周期的价，没有这个周期就按年价 / 月价）；
     *   抵扣 = 当前版本「实付且没用掉」的部分：覆盖当前版本的每笔已付订单（subscription_periods）实付 × 剩余时长 / 该笔覆盖时长。
     * 抵扣只看实际付了多少，不看今天的价目表、不看续费时换过的周期；平台指派 / 试用 / 迁移来的订阅抵扣为 0；
     * 抵扣最多抵到目标版本剩余期价值（应付不会为负）。
     *
     * @return array<string, mixed>
     */
    private function proration(object $sub, object $current, object $target): array
    {
        $now = now();
        $expires = Carbon::parse($sub->expires_at);
        $remainDays = max(0, (int) ceil($now->diffInSeconds($expires, false) / 86400));
        $cycle = $sub->cycle ?: 'YEAR';
        $tgt = $this->catalog->skuFor($target->code, $cycle) ?? $this->catalog->skuFor($target->code, 'YEAR') ?? $this->catalog->skuFor($target->code, 'MONTH');
        if ($tgt === null) {
            throw BillingException::invalid('UNKNOWN_SKU', '目标版本没有价格');
        }
        $tgtDays = self::CYCLE_DAYS[$tgt->cycle] ?? 30 * (int) $tgt->months;
        // 整数算：分 × 天 / 周期天数，四舍五入
        $newValue = intdiv((int) $tgt->price_cents * $remainDays * 2 + $tgtDays, $tgtDays * 2);
        $unused = $this->subscriptions->unusedPaid($sub);
        $credit = min($unused['credit_cents'], $newValue);
        $payable = $newValue - $credit;

        return [
            'sku_code' => $tgt->code,
            'cycle' => $sub->cycle,
            'months' => 0,
            'list_cents' => $newValue,
            'credit_cents' => $credit,
            'payable_cents' => $payable,
            'breakdown' => [
                'from' => $current->code,
                'to' => $target->code,
                'remaining_days' => $remainDays,
                'expires_at' => $expires->toIso8601String(),
                'current' => [
                    'source' => $sub->source,
                    'unused_paid_cents' => $unused['credit_cents'],
                    'credit_cents' => $credit,
                    'periods' => $unused['periods'],
                ],
                'target' => ['sku_code' => $tgt->code, 'price_cents' => (int) $tgt->price_cents, 'cycle_days' => $tgtDays, 'remaining_value_cents' => $newValue],
                'formula' => '剩余天数 × 目标日单价（四舍五入到分）− 当前版本实付未用部分（每笔实付 × 剩余时长 / 覆盖时长，不超过前者）',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function quotePack(object $sub, object $current, array $in, int $qty): array
    {
        if ($qty > 100) {
            throw BillingException::invalid('QTY_TOO_LARGE', '一次最多买 100 份');
        }
        $code = strtoupper((string) ($in['sku_code'] ?? $in['pack_code'] ?? ''));
        $pack = $this->catalog->pack($code);
        if ($pack === null || (int) $pack->status !== 1) {
            throw BillingException::invalid('UNKNOWN_PACK', '没有这个资源包', ['sku_code' => $code]);
        }
        if ((int) $current->rank < (int) $pack->min_edition_rank || $sub->is_trial || in_array($current->code, ['INTERNAL', 'SANDBOX'], true)) {
            throw BillingException::conflict('PACK_NOT_ALLOWED', '当前版本不能购买资源包，请先升级到基础版及以上', ['upgrade_to' => 'BASIC']);
        }
        $price = (int) $pack->price_cents * $qty;

        return [
            'pack_code' => $pack->code,
            'list_cents' => $price,
            'credit_cents' => 0,
            'payable_cents' => $price,
            'breakdown' => [
                'pack' => $pack->code, 'meter' => $pack->meter_key, 'amount' => (int) $pack->amount * $qty,
                'unit_price_cents' => (int) $pack->price_cents, 'qty' => $qty,
                'expires_at' => $this->packExpiry($sub, $pack)->toIso8601String(),
            ],
        ];
    }

    private function packExpiry(object $sub, object $pack): Carbon
    {
        if ($pack->validity === '12M' || $sub->expires_at === null) {
            return now()->addMonthsNoOverflow(12);
        }

        return Carbon::parse($sub->expires_at);
    }

    /** @return array<string, mixed> */
    public function createOrder(int $companyId, string $quoteNo, int $userId, array $invoice = []): array
    {
        $order = DB::transaction(function () use ($companyId, $quoteNo, $userId, $invoice) {
            $q = DB::table('quotes')->where('quote_no', $quoteNo)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($q === null) {
                throw BillingException::notFound('报价不存在');
            }
            $existing = DB::table('orders')->where('quote_no', $quoteNo)->first();
            if ($existing !== null) {
                return $existing; // 同一张报价重复下单：返回已有订单（幂等）
            }
            if (Carbon::parse($q->expires_at)->lt(now())) {
                throw BillingException::conflict('QUOTE_EXPIRED', '报价已过期，请重新报价');
            }
            $orderNo = Ids::make('OD');
            DB::table('orders')->insert([
                'order_no' => $orderNo,
                'company_id' => $companyId,
                'quote_no' => $quoteNo,
                'type' => $q->type,
                'sku_code' => $q->sku_code,
                'pack_code' => $q->pack_code,
                'edition_code' => $q->edition_code,
                'cycle' => $q->cycle,
                'qty' => $q->qty,
                'months' => $q->months,
                'list_cents' => $q->list_cents,
                'credit_cents' => $q->credit_cents,
                'payable_cents' => $q->payable_cents,
                'status' => 'PENDING',
                'basis_revision' => $q->basis_revision,
                'breakdown' => $q->breakdown,
                // 升级的折算按天变，订单只留 1 天；其他订单 7 天（覆盖对公转账人工审核）
                'expires_at' => $q->type === 'UPGRADE' ? now()->addDay() : now()->addMinutes((int) config('billing.order_ttl_minutes')),
                'invoice_title' => $invoice['invoice_title'] ?? null,
                'invoice_tax_no' => $invoice['invoice_tax_no'] ?? null,
                'invoice_tax_rate_bp' => $invoice['invoice_tax_rate_bp'] ?? null,
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('quotes')->where('id', $q->id)->update(['used_at' => now(), 'updated_at' => now()]);

            return DB::table('orders')->where('order_no', $orderNo)->first();
        });

        return $this->presentOrder($order, true);
    }

    /**
     * 余额支付 + 履约，一个事务（§5.3）。重复支付同一张已付订单返回原结果。
     *
     * @return array<string, mixed>
     */
    public function pay(int $companyId, string $orderNo, bool $useGift, int $userId, ?string $source = null): array
    {
        // 付款来源：MAIN（默认，企业余额）或 TYPED:{钱包类型}（如预存款，product/13 H1 / P1 §4.3）
        $sourceCode = PartnerOrderService::parseSource($source);
        $peek = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->first();
        if ($peek !== null && PartnerOrderService::isPartnerType($peek->type)) {
            return $this->payPartner($companyId, $orderNo, $useGift, $userId, $sourceCode);
        }
        if ($peek !== null && MarketOrderService::isMarketType($peek->type)) {
            return $this->payMarket($companyId, $orderNo, $useGift, $userId, $sourceCode);
        }
        $order = DB::transaction(function () use ($companyId, $orderNo, $useGift, $userId, $sourceCode) {
            // 锁顺序：订阅 → 订单 → 钱包
            $this->subscriptions->current($companyId);
            $sub = DB::table('subscriptions')->where('company_id', $companyId)->lockForUpdate()->first();
            $order = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($order === null) {
                throw BillingException::notFound('订单不存在');
            }
            if ($order->status === 'PAID') {
                return $order;
            }
            if ($order->status !== 'PENDING') {
                throw BillingException::conflict('ORDER_NOT_PAYABLE', '订单已关闭或已取消', ['status' => $order->status]);
            }
            if ($order->expires_at !== null && Carbon::parse($order->expires_at)->lt(now())) {
                throw BillingException::conflict('ORDER_EXPIRED', '订单已超时，请重新下单');
            }
            if ($order->type !== 'PACK' && (int) $sub->revision !== (int) $order->basis_revision) {
                throw BillingException::conflict('QUOTE_STALE', '套餐状态已变化，请重新报价');
            }
            if ($order->type === 'PACK') {
                $this->revalidatePack($sub, $order);
            }

            if ($sourceCode !== null) {
                $r = $this->partnerOrders->payFromTyped($companyId, $sourceCode, (string) $order->type, (int) $order->payable_cents, $useGift, 'ORDER_PAY', $orderNo, 'order-pay:'.$orderNo, $userId);
                $paid = ['gift' => 0, 'cash' => 0, 'typed' => $r['typed']];
            } else {
                $paid = $this->wallets->pay($companyId, (int) $order->payable_cents, $useGift, 'ORDER_PAY', $orderNo, 'order-pay:'.$orderNo, $userId) + ['typed' => 0];
            }
            $update = [
                'status' => 'PAID',
                'paid_gift_cents' => $paid['gift'],
                'paid_cash_cents' => $paid['cash'],
                'paid_at' => now(),
                'updated_at' => now(),
            ];
            if ($paid['typed'] > 0) {
                $update += ['paid_typed_cents' => $paid['typed'], 'paid_wallet_code' => strtoupper((string) $sourceCode)];
            }
            DB::table('orders')->where('id', $order->id)->update($update);
            $this->fulfil($sub, $order, $userId);
            $this->redeemCoupon($order, $userId);
            DB::table('orders')->where('id', $order->id)->update(['fulfilled_at' => now(), 'updated_at' => now()]);
            // 应用市场 K8：这个版本配了赠送应用就投 market 发赠品授权（没配什么都不做）
            $this->editionGifts->onEditionPaid($order, DB::table('subscriptions')->where('company_id', $companyId)->value('expires_at'));
            // 服务商体系 V2 · N2：记推广佣金计提来源（只写库、不抛异常；同一付款只记一次）
            app(\App\Billing\Commission\CommissionService::class)->capture($orderNo);

            return DB::table('orders')->where('id', $order->id)->first();
        });
        $this->marketOutbox->flush($orderNo);
        // 事务外查归属、计提（失败由 billing:commission run 兜底）
        app(\App\Billing\Commission\CommissionService::class)->processOrder($orderNo);

        return $this->presentOrder($order, true);
    }

    /**
     * 应用市场订单（product/15 MH1）：不碰订阅，锁顺序 订单 → 钱包。付完回调 market（外发箱）。
     *
     * @return array<string, mixed>
     */
    private function payMarket(int $companyId, string $orderNo, bool $useGift, int $userId, ?string $sourceCode): array
    {
        $order = DB::transaction(function () use ($companyId, $orderNo, $useGift, $userId, $sourceCode) {
            $order = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($order === null) {
                throw BillingException::notFound('订单不存在');
            }
            if ($order->status === 'PAID') {
                return $order;
            }
            $this->marketOrders->assertPayable($order);

            return $this->marketOrders->payLocked($order, $useGift, $sourceCode, $userId);
        });
        $this->marketOutbox->flush($orderNo);
        // N2：市场订单的佣金来源在 payLocked 里记；这里事务外立即计提（失败由 cron 兜底）
        app(\App\Billing\Commission\CommissionService::class)->processOrder($orderNo);

        return $this->presentOrder($order, true);
    }

    /**
     * 伙伴年费 / 钱包充值 / 违约账单补缴（product/13 H1、H4）：不碰订阅，锁顺序 订单 → 钱包。付完回调 partner-service。
     *
     * @return array<string, mixed>
     */
    private function payPartner(int $companyId, string $orderNo, bool $useGift, int $userId, ?string $sourceCode): array
    {
        $order = DB::transaction(function () use ($companyId, $orderNo, $useGift, $userId, $sourceCode) {
            $order = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($order === null) {
                throw BillingException::notFound('订单不存在');
            }
            if ($order->status === 'PAID') {
                return $order;
            }
            if ($order->status !== 'PENDING') {
                throw BillingException::conflict('ORDER_NOT_PAYABLE', '订单已关闭或已取消', ['status' => $order->status]);
            }
            if ($order->type === 'PENALTY') {
                return $this->penalties->payArrearsLocked($order, $sourceCode, $userId, $this->partnerOrders);
            }
            if ($order->expires_at !== null && Carbon::parse($order->expires_at)->lt(now())) {
                throw BillingException::conflict('ORDER_EXPIRED', '订单已超时，请重新下单');
            }

            return $this->partnerOrders->payLocked($order, $useGift, $sourceCode, $userId);
        });
        $this->callbacks->flushOrder($orderNo);

        return $this->presentOrder($order, true);
    }

    /** 报价 / 付款时检查套餐券能不能用（付款时加锁） */
    private function usableCoupon(int $companyId, int $couponId, string $type, string $editionCode, bool $lock): object
    {
        $q = DB::table('edition_coupons')->where('id', $couponId)->where('company_id', $companyId);
        $c = $lock ? $q->lockForUpdate()->first() : $q->first();
        if ($c === null || $c->status !== 'ACTIVE' || ($c->expires_at !== null && Carbon::parse($c->expires_at)->lte(now()))) {
            throw BillingException::conflict('COUPON_UNAVAILABLE', '套餐券不可用（不存在、已用、已收回或已过期）');
        }
        if (! in_array($type, ['NEW', 'RENEW', 'UPGRADE'], true) || $c->edition_code !== $editionCode) {
            throw BillingException::conflict('COUPON_UNAVAILABLE', '这张套餐券只能在新购、续费或升级到'.$c->edition_code.'时使用', ['edition_code' => $c->edition_code]);
        }

        return $c;
    }

    /** 付款履约后用掉套餐券：到期日再顺延券上的月数（只顺延，不改已付时间段；券不可用就整笔回滚） */
    private function redeemCoupon(object $order, int $userId): void
    {
        $b = json_decode((string) $order->breakdown, true) ?: [];
        $couponId = (int) ($b['coupon']['id'] ?? 0);
        if ($couponId <= 0) {
            return;
        }
        $c = $this->usableCoupon((int) $order->company_id, $couponId, (string) $order->type, (string) $order->edition_code, true);
        $sub = DB::table('subscriptions')->where('company_id', $order->company_id)->lockForUpdate()->first();
        if ($sub->expires_at === null) {
            return;
        }
        $expires = Carbon::parse($sub->expires_at)->addMonthsNoOverflow((int) $c->months);
        $this->subscriptions->apply($sub, [
            'expires_at' => $expires, 'grace_ends_at' => $expires->copy()->addDays((int) config('billing.grace_days')),
            'pending_edition_code' => $sub->pending_edition_code, 'pending_cycle' => $sub->pending_cycle,
            'pending_months' => (int) $sub->pending_months, 'pending_order_no' => $sub->pending_order_no,
        ], 'COUPON_REDEEM', $order->order_no, $userId, '套餐券顺延 '.$c->months.' 个月');
        DB::table('edition_coupons')->where('id', $c->id)->update(['status' => 'USED', 'used_order_no' => $order->order_no, 'used_at' => now(), 'updated_at' => now()]);
    }

    /**
     * 资源包付款时复核（复核 P2-4）：下单后可能回落了免费版、进了试用 / 内部版，或者平台下架 / 改价了这个包。
     */
    private function revalidatePack(object $sub, object $order): void
    {
        $pack = $this->catalog->pack((string) $order->pack_code);
        if ($pack === null || (int) $pack->status !== 1) {
            throw BillingException::conflict('PACK_NOT_FOR_SALE', '这个资源包已下架，请重新选择');
        }
        $current = $this->catalog->editionOrFail((string) $sub->edition_code);
        if ((int) $current->rank < (int) $pack->min_edition_rank || $sub->is_trial || in_array($current->code, ['INTERNAL', 'SANDBOX'], true)) {
            throw BillingException::conflict('PACK_NOT_ALLOWED', '当前版本不能购买资源包，请先升级到基础版及以上', ['upgrade_to' => 'BASIC']);
        }
        if ((int) $pack->price_cents * (int) $order->qty !== (int) $order->list_cents) {
            throw BillingException::conflict('QUOTE_STALE', '资源包价格已变化，请重新报价');
        }
    }

    /** 升级当期的月度额度（S13-3）：只有 prorated 才折；返回 null = 整月给 */
    private function upgradeQuota(object $sub, object $target): ?string
    {
        $days = (int) ceil(now()->diffInSeconds(Carbon::parse($sub->expires_at), false) / 86400);
        if (config('billing.upgrade_quota_mode') !== 'prorated' || $days >= 30) {
            return null;
        }
        $old = EntitlementService::subQuotas($sub, $this->catalog->quotas((string) $sub->edition_code, (int) $sub->edition_version));
        $q = [];
        foreach ($this->catalog->quotas($target->code, (int) $target->version) as $k => $new) {
            $from = (int) ($old[$k] ?? 0);
            // 只折按月清零的用量类；不限量（-1）和没变多的不折
            if ($this->catalog->meter((string) $k)?->type === 'FLOW' && (int) $new > $from && $from >= 0) {
                $q[$k] = $from + intdiv(((int) $new - $from) * max(0, $days), 30);
            }
        }

        return json_encode(['edition' => $target->code, 'until' => Carbon::parse($sub->expires_at)->getTimestamp(), 'days' => $days, 'quotas' => $q]);
    }

    /** 新购从哪天起算（S13-6）：默认付款当天；开了 from_expiry 时，宽限期内买同版本或更低版本从原到期日接着算 */
    private function newStart(object $sub, object $target): Carbon
    {
        $current = $this->catalog->edition((string) $sub->edition_code);
        $continue = config('billing.grace_new_mode') === 'from_expiry' && $sub->status === 'GRACE' && $sub->expires_at !== null
            && ! $sub->is_trial && $current !== null && (int) $target->rank <= (int) $current->rank;

        return $continue ? Carbon::parse($sub->expires_at) : now();
    }

    private function fulfil(object $sub, object $order, int $userId): void
    {
        $grace = (int) config('billing.grace_days');
        $months = (int) $order->months;
        $paid = (int) DB::table('orders')->where('id', $order->id)->value(DB::raw('paid_gift_cents + paid_cash_cents + paid_typed_cents'));
        $cid = (int) $order->company_id;
        switch ($order->type) {
            case 'NEW':
                $edition = $this->catalog->editionOrFail((string) $order->edition_code);
                $start = $this->newStart($sub, $edition);
                $expires = $start->copy()->addMonthsNoOverflow($months);
                $this->subscriptions->apply($sub, [
                    'edition_code' => $edition->code, 'edition_version' => (int) $edition->version, 'cycle' => $order->cycle,
                    'status' => 'ACTIVE', 'is_trial' => false, 'started_at' => $start, 'expires_at' => $expires,
                    'grace_ends_at' => $expires->copy()->addDays($grace), 'source' => 'ORDER', 'last_order_no' => $order->order_no,
                ], 'ORDER_NEW', $order->order_no, $userId, null);
                // 新买：之前的段（宽限期里的旧订阅等）作废，只记这一笔
                $this->subscriptions->voidPeriods($cid, 'ORDER_NEW');
                $this->subscriptions->addPeriod($cid, $order->order_no, $edition->code, $start, $expires, $paid);
                break;
            case 'RENEW':
                $from = Carbon::parse($sub->expires_at);
                $expires = $from->copy()->addMonthsNoOverflow($months);
                $this->subscriptions->apply($sub, [
                    'cycle' => $order->cycle, 'status' => 'ACTIVE', 'expires_at' => $expires,
                    'grace_ends_at' => $expires->copy()->addDays($grace), 'source' => 'ORDER', 'last_order_no' => $order->order_no,
                ], 'ORDER_RENEW', $order->order_no, $userId, null);
                // 续费这一段：从原到期日到新到期日，实付就是这一单
                $this->subscriptions->addPeriod($cid, $order->order_no, (string) $sub->edition_code, $from, $expires, $paid);
                break;
            case 'UPGRADE':
                $edition = $this->catalog->editionOrFail((string) $order->edition_code);
                // 带过来的抵扣按付款这一刻重算，不超过报价时的抵扣（报价到付款之间又用掉的时间不白送）
                $carried = min((int) $order->credit_cents, $this->subscriptions->unusedPaid($sub)['credit_cents']);
                $this->subscriptions->apply($sub, [
                    'edition_code' => $edition->code, 'edition_version' => (int) $edition->version,
                    'source' => 'ORDER', 'last_order_no' => $order->order_no,
                    'upgrade_quota' => $this->upgradeQuota($sub, $edition),
                ], 'ORDER_UPGRADE', $order->order_no, $userId, null);
                // 旧版本的段价值已经折进这一单：作废旧段，新记一段 [现在, 到期]，价值 = 带过来的抵扣 + 升级实付
                $this->subscriptions->voidPeriods($cid, 'ORDER_UPGRADE');
                $this->subscriptions->addPeriod($cid, $order->order_no, $edition->code, now(), $sub->expires_at, $carried + $paid);
                break;
            case 'DOWNGRADE':
                $this->subscriptions->apply($sub, [
                    'pending_edition_code' => $order->edition_code, 'pending_cycle' => $order->cycle,
                    'pending_months' => $months, 'pending_order_no' => $order->order_no,
                ], 'ORDER_DOWNGRADE_SCHEDULED', $order->order_no, $userId, '到期后生效');
                if ($months > 0 && $sub->expires_at !== null) {
                    $from = Carbon::parse($sub->expires_at);
                    $this->subscriptions->addPeriod($cid, $order->order_no, (string) $order->edition_code, $from, $from->copy()->addMonthsNoOverflow($months), $paid);
                }
                break;
            case 'PACK':
                $pack = $this->catalog->pack((string) $order->pack_code);
                DB::table('pack_instances')->insert([
                    'company_id' => $order->company_id, 'pack_code' => $pack->code, 'meter_key' => $pack->meter_key,
                    'total' => (int) $pack->amount * (int) $order->qty, 'used' => 0, 'source' => 'ORDER', 'order_no' => $order->order_no,
                    'starts_at' => now(), 'expires_at' => $this->packExpiry($sub, $pack), 'created_by' => $userId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                break;
        }
    }

    /** @return array<string, mixed> */
    public function cancel(int $companyId, string $orderNo): array
    {
        $order = DB::transaction(function () use ($companyId, $orderNo) {
            $o = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($o === null) {
                throw BillingException::notFound('订单不存在');
            }
            if ($o->status !== 'PENDING') {
                throw BillingException::conflict('ORDER_NOT_CANCELLABLE', '只有待支付的订单能取消', ['status' => $o->status]);
            }
            if ($o->type === 'PENALTY') {
                throw BillingException::conflict('ORDER_NOT_CANCELLABLE', '违约账单不能由企业取消（有异议请在申诉期内申诉）', ['status' => $o->status]);
            }
            DB::table('orders')->where('id', $o->id)->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'updated_at' => now()]);
            $o = DB::table('orders')->where('id', $o->id)->first();
            $this->callbacks->enqueue($o, 'CANCELLED');
            $this->marketOrders->notify($o, 'CANCELLED');

            return $o;
        });
        if (PartnerOrderService::isPartnerType($order->type)) {
            $this->callbacks->flushOrder($orderNo);
        }
        if (MarketOrderService::isMarketType($order->type)) {
            $this->marketOutbox->flush($orderNo);
        }

        return $this->presentOrder($order, true);
    }

    /** @return array<string, mixed> */
    public function presentOrder(object $o, bool $withAmounts): array
    {
        $out = [
            'title' => $this->title($o),
            'channel' => $o->status === 'PAID' ? 'BALANCE' : null,
            'pay_expires_at' => $o->status === 'PENDING' && $o->expires_at ? Carbon::parse($o->expires_at)->toIso8601String() : null,
            'order_no' => $o->order_no,
            'type' => $o->type,
            'sku_code' => $o->sku_code,
            'pack_code' => $o->pack_code,
            'edition_code' => $o->edition_code,
            'cycle' => $o->cycle,
            'qty' => (int) $o->qty,
            'status' => $o->status,
            'created_at' => Carbon::parse($o->created_at)->toIso8601String(),
            'expires_at' => $o->expires_at ? Carbon::parse($o->expires_at)->toIso8601String() : null,
            'paid_at' => $o->paid_at ? Carbon::parse($o->paid_at)->toIso8601String() : null,
            'invoice' => [
                'title' => $o->invoice_title, 'tax_no' => $o->invoice_tax_no,
                'tax_rate_bp' => $o->invoice_tax_rate_bp !== null ? (int) $o->invoice_tax_rate_bp : null,
                // 百分比（6 = 6%）
                'tax_rate' => $o->invoice_tax_rate_bp !== null ? (int) $o->invoice_tax_rate_bp / 100 : null,
                'status' => $o->invoice_status,
            ],
        ];
        if ($withAmounts) {
            $out += [
                'amount_cents' => (int) $o->payable_cents,
                'paid_cents' => (int) $o->paid_gift_cents + (int) $o->paid_cash_cents,
                'cash_cents' => (int) $o->paid_cash_cents,
                'gift_cents' => (int) $o->paid_gift_cents,
                'lines' => $this->lines($o),
                'list_cents' => (int) $o->list_cents,
                'credit_cents' => (int) $o->credit_cents,
                'payable_cents' => (int) $o->payable_cents,
                'paid_gift_cents' => (int) $o->paid_gift_cents,
                'paid_cash_cents' => (int) $o->paid_cash_cents,
                'breakdown' => json_decode((string) $o->breakdown, true),
            ];
            if (! PartnerOrderService::isPartnerType($o->type) && ! MarketOrderService::isMarketType($o->type)) {
                $out['refunded_cents'] = (int) ($o->refunded_cents ?? 0); // S13-5：退到余额的现金
            }
            if ((int) ($o->paid_typed_cents ?? 0) > 0) {
                $out['paid_cents'] += (int) $o->paid_typed_cents;
                $out['paid_typed_cents'] = (int) $o->paid_typed_cents;
                $out['paid_wallet_code'] = $o->paid_wallet_code;
            }
        }
        if (PartnerOrderService::isPartnerType($o->type)) {
            // 伙伴类订单：分行入账、违约账单冻结 / 待缴等（只加字段）
            $out += $this->partnerOrders->extra($o);
            if ($o->type === 'PENALTY') {
                $out['pay_expires_at'] = null;
            }
            if (in_array($o->status, ['PAID', 'PENDING'], true) && (int) ($o->paid_typed_cents ?? 0) > 0 && (int) $o->paid_cash_cents === 0) {
                $out['channel'] = 'TYPED:'.$o->paid_wallet_code;
            }
        }
        if (MarketOrderService::isMarketType($o->type)) {
            // 应用市场订单：行明细、已退、跳市场订单详情的链接（只加字段）
            $out += $this->marketOrders->extra($o);
            if ($o->status === 'PAID' && (int) ($o->paid_typed_cents ?? 0) > 0 && (int) $o->paid_cash_cents === 0 && (int) $o->paid_gift_cents === 0) {
                $out['channel'] = 'TYPED:'.$o->paid_wallet_code;
            }
        }

        return $out;
    }
}
