<?php

namespace App\Modules\Trade\Services;

use App\Modules\Catalog\Services\InstallGate;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Sequence;
use App\Modules\Promo\Services\PromoEngine;
use App\Modules\Refund\Services\RefundPrep;
use App\Modules\Refund\Services\RefundSwitches;
use App\Modules\Refund\Services\RefundTerms;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 市场订单（M1 §3.4 §3.6，契约 §7.1、MZ6）：一单一付、按行拆结算；钱一律在 billing，**价格只信 market 服务端**。
 *
 *   submit($token, ...)      消费一次性 submit_token → 重算比对（变化 → PRICE_CHANGED）→ 写订单 + 快照 → 金额 > 0 建 billing 单
 *   pay($order)              (重新) 建 billing 单，返回收银台数据（幂等键 = 市场订单号）
 *   onBillingCallback($d)    MH2 回调：**只当通知**，先反查 billing 订单（状态 / 金额 / 企业 / ref）一致才履约
 *   close($order, ...)       超时 / 买家取消；billing 说已付则转履约；本地没有 billing 单号时先按市场订单号反查，问不清楚就不关
 *   refund($order, ...)      按行部分退（MH3），回调成功后 applyRefund 改行、收授权、冲回结算
 *   poll()                   兜底查单（每 5 分钟）
 */
final class Orders
{
    public const STATES = ['PENDING_PAY', 'TRANSFER_REVIEW', 'PAID', 'FULFILLING', 'PARTIAL', 'DELIVERED', 'COMPLETED', 'CLOSED', 'REFUNDED'];

    /** 依赖行到了这些状态，后面的行才能开工 */
    public const DEP_READY = ['DELIVERED', 'COMPLETED', 'OWNED', 'PART_REFUNDED'];

    /** 开通一行的占用时间 */
    public const OPEN_LEASE_MINUTES = 10;

    /** 本地关单时 billing 还没有这张单的，关单后多少小时内继续反查（建单请求可能迟到） */
    public const LATE_BILL_HOURS = 24;

    private const OPEN = ['PENDING_PAY', 'TRANSFER_REVIEW'];

    private const BILL_PAID = ['PAID', 'COMPLETED', 'SUCCESS'];

    private const BILL_CLOSED = ['CLOSED', 'CANCELLED', 'EXPIRED'];

    public function __construct(
        private readonly Checkout $checkout,
        private readonly BillingClient $billing,
        private readonly Sequence $seq,
        private readonly OrderLines $lines,
        private readonly PromoEngine $promo,
        private readonly Notifier $notifier,
    ) {}

    /** @return array{order_no:string, status:string, pay_cents:int, cashier:?array} */
    public function submit(string $token, int $companyId, int $userId, array $opts = []): array
    {
        $row = DB::table('mkt_checkout_tokens')->where('token_hash', hash('sha256', $token))->first();
        if ($row === null || (int) $row->company_id !== $companyId) {
            throw MarketException::validation(['submit_token' => ['确认单已失效，请重新确认']]);
        }
        if ($row->used_at !== null) {
            if ($row->order_no) {
                $o = DB::table('mkt_orders')->where('order_no', $row->order_no)->first();

                return ['order_no' => $row->order_no, 'status' => $o->status ?? 'UNKNOWN', 'pay_cents' => (int) ($o->pay_cents ?? 0), 'cashier' => null, 'duplicate' => true];
            }
            throw MarketException::duplicate('确认单已提交');
        }
        if ($row->expires_at <= Clock::ts()) {
            throw MarketException::validation(['submit_token' => ['确认单已过期，请重新确认']]);
        }
        $old = Clock::decode($row->quote);
        $input = (array) ($old['input'] ?? []);
        // 重算（续费 / 加购的行由 License 组好，原样重放；普通购买重新展开）
        $fresh = ! empty($old['replay_lines'])
            ? $this->checkout->quoteLines($companyId, $userId, $old['replay_lines'], $input) + ['replay_lines' => $old['replay_lines']]
            : $this->checkout->quote($companyId, $userId, $input);
        if ($fresh['quote_hash'] !== $row->quote_hash) {
            throw MarketException::priceChanged(['before' => $old['totals'] ?? null, 'after' => $fresh['totals'], 'precheck' => $fresh['precheck']]);
        }
        if (! $fresh['can_submit']) {
            throw MarketException::precheckFailed($fresh['precheck']['items']);
        }
        $terms = RefundTerms::check($opts['refund_terms'] ?? null, (int) ($fresh['totals']['pay_cents'] ?? 0));
        unset($opts['refund_terms']);
        $kind = (string) ($old['kind'] ?? $input['kind'] ?? 'NEW');
        $orderNo = $this->seq->next('MO');
        DB::transaction(function () use ($row, $orderNo, $fresh, $companyId, $userId, $opts, $kind, $old, $terms) {
            $won = DB::table('mkt_checkout_tokens')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now(), 'order_no' => $orderNo]);
            if ($won !== 1) {
                throw MarketException::duplicate('确认单已提交');
            }
            $this->persist($orderNo, $companyId, $userId, $fresh, $kind, $opts + ['renew_license_id' => $old['license_id'] ?? null]);
            $terms !== null && RefundTerms::save($orderNo, $companyId, $userId, $terms);
        });
        $order = DB::table('mkt_orders')->where('order_no', $orderNo)->first();
        if ((int) $order->pay_cents === 0) {
            $this->markPaid($order, ['status' => 'PAID', 'paid_cents' => 0, 'paid_at' => Clock::ts()], 'free');

            return ['order_no' => $orderNo, 'status' => (string) DB::table('mkt_orders')->where('id', $order->id)->value('status'), 'pay_cents' => 0, 'cashier' => null];
        }

        return ['order_no' => $orderNo, 'status' => 'PENDING_PAY', 'pay_cents' => (int) $order->pay_cents, 'cashier' => $this->pay($order)];
    }

    /** 系统建单（自动续费 T-3、平台代建）：不经 submit_token，直接用服务端算好的 quote */
    public function createFromQuote(int $companyId, int $userId, array $quote, string $kind, array $opts = [], bool $autoPay = false): array
    {
        $orderNo = $this->seq->next('MO');
        DB::transaction(fn () => $this->persist($orderNo, $companyId, $userId, $quote, $kind, $opts));
        $order = DB::table('mkt_orders')->where('order_no', $orderNo)->first();
        if ((int) $order->pay_cents === 0) {
            $this->markPaid($order, ['status' => 'PAID', 'paid_cents' => 0, 'paid_at' => Clock::ts()], 'free');

            return ['order_no' => $orderNo, 'status' => 'PAID', 'pay_cents' => 0, 'cashier' => null];
        }

        return ['order_no' => $orderNo, 'status' => 'PENDING_PAY', 'pay_cents' => (int) $order->pay_cents, 'cashier' => $this->pay($order, $autoPay)];
    }

    /** 订单 + 行 + 快照 + 锁定营销（同一事务） */
    private function persist(string $orderNo, int $companyId, int $userId, array $q, string $kind, array $opts): void
    {
        $t = $q['totals'];
        $title = (string) ($q['lines'][0]['title'] ?? '应用市场订单');
        if (count($q['lines']) > 1) {
            $title .= ' 等 '.count($q['lines']).' 项';
        }
        $pr = isset($q['input']['purchase_request_id']) ? DB::table('mkt_purchase_requests')->where('id', (int) $q['input']['purchase_request_id'])->where('company_id', $companyId)->first() : null;
        $orderId = (int) DB::table('mkt_orders')->insertGetId([
            'order_no' => $orderNo, 'company_id' => $companyId, 'user_id' => $userId, 'requester_user_id' => $pr->user_id ?? null, 'kind' => $kind,
            'billing_type' => match ($kind) { 'RENEW' => 'MARKET_RENEW', 'ADDON' => 'MARKET_ADDON', default => 'MARKET' },
            'status' => (int) $t['pay_cents'] === 0 ? 'PAID' : 'PENDING_PAY', 'title' => mb_substr($title, 0, 255),
            'list_cents' => $t['list_cents'], 'discount_cents' => $t['discount_cents'], 'owned_deduct_cents' => $t['owned_deduct_cents'], 'coupon_cents' => $t['coupon_cents'],
            'subsidy_cents' => $t['subsidy_cents'], 'pay_cents' => $t['pay_cents'],
            'target' => Clock::json($q['input']['target'] ?? null), 'invoice' => Clock::json($opts['invoice'] ?? null), 'promos' => Clock::json($q['promos'] ?: null),
            'purchase_request_id' => $pr->id ?? null, 'cart_id' => $q['input']['cart_id'] ?? null, 'renew_license_id' => $opts['renew_license_id'] ?? null,
            'install_now' => (bool) ($opts['install_now'] ?? false),
            'pay_deadline_at' => Clock::now()->addMinutes((int) config('market.trade.pay_timeout_minutes', 30))->format('Y-m-d H:i:s'),
            'quote_hash' => $q['quote_hash'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($q['lines'] as $l) {
            $p = DB::table('mkt_products')->where('id', $l['product_id'])->first();
            // 结算模式按商品 sale_mode（MS2 切换）；撮合开关关着、或不是伙伴商品时一律经销（MZ6）
            $mp = ($p->sale_mode ?? 'RESALE') === 'MARKETPLACE' && (int) $l['owner_partner_id'] > 0 && app(\App\Modules\Core\Services\Features::class)->on('marketplace');
            DB::table('mkt_order_lines')->insert([
                'order_id' => $orderId, 'order_no' => $orderNo, 'line_no' => (int) $l['line_no'], 'company_id' => $companyId, 'product_id' => (int) $l['product_id'], 'sku_id' => (int) $l['sku_id'],
                'version_id' => $l['version_id'] ?? null, 'product_type' => (string) $l['product_type'], 'title' => mb_substr((string) ($l['title'] ?? ''), 0, 128), 'fulfill_type' => (string) $l['fulfill_type'],
                'bundle_group' => $l['bundle_group'] ?? null, 'bundle_product_id' => $l['bundle_product_id'] ?? null, 'depends_on_line_no' => $l['depends_on_line_no'] ?? null,
                'is_core' => (bool) ($l['is_core'] ?? false), 'owner_partner_id' => (int) $l['owner_partner_id'], 'listing_role_id' => $l['listing_role_id'] ?? null, 'qty' => (int) $l['qty'],
                'list_price_cents' => (int) $l['list_price_cents'], 'promo_price_cents' => (int) $l['promo_price_cents'], 'alloc_cents' => (int) $l['alloc_cents'],
                'owned_deduct_cents' => (int) $l['owned_deduct_cents'], 'discount_cents' => (int) $l['discount_cents'], 'discount_bearer' => (string) ($l['discount_bearer'] ?? 'PARTNER'),
                'subsidy_cents' => (int) $l['subsidy_cents'], 'coupon_cents' => (int) ($l['coupon_cents'] ?? 0), 'platform_borne_cents' => (int) ($l['platform_borne_cents'] ?? 0),
                'pay_cents' => (int) $l['pay_cents'], 'commission_bp' => (int) $l['commission_bp'], 'partner_net_cents' => (int) $l['partner_net_cents'],
                'tax_code' => $l['tax_code'] ?? null, 'pricing_snapshot_id' => isset($l['pricing_snapshot_id']) ? (string) $l['pricing_snapshot_id'] : null,
                'campaign_id' => $l['campaign_id'] ?? null, 'owned_license_id' => $l['owned_license_id'] ?? null, 'status' => 'CREATED',
                'settle_mode' => $mp ? 'MARKETPLACE' : 'RESALE',
                'seller_partner_id' => $mp ? (int) $l['owner_partner_id'] : (int) config('market.platform_seller_id', 1),
                'payee_id' => $mp ? 'PARTNER:'.(int) $l['owner_partner_id'] : 'PLATFORM',
                'invoice_issuer_id' => $mp ? (int) $l['owner_partner_id'] : (int) config('market.platform_invoice_issuer_id', 1),
                'after_sale_days' => (int) ($p->after_sale_days ?? config('market.trade.default_after_sale_days', 7)),
                'period_months' => $l['period_months'] ?? null, 'seats' => $l['seats'] ?? null, 'meta' => Clock::json($l['meta'] ?? null),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        app(\App\Modules\Distribution\Services\Distribution::class)->stampOrder($orderId, $companyId, $userId, $kind); // 官网 Q4：分销人 + 比例快照（只加列）
        DB::table('mkt_order_snapshots')->insert(['order_no' => $orderNo, 'company_id' => $companyId, 'lines_json' => json_encode($q['lines'], JSON_UNESCAPED_UNICODE),
            'quote_json' => json_encode(array_diff_key($q, ['lines' => 1]), JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkt_order_logs')->insert(['order_no' => $orderNo, 'from' => null, 'to' => (int) $t['pay_cents'] === 0 ? 'PAID' : 'PENDING_PAY', 'reason' => '下单', 'operator_id' => $userId, 'created_at' => now()]);
        $this->promo->lock($orderNo, $q['promos'], $q['lines']);
        if ($pr !== null) {
            DB::table('mkt_purchase_requests')->where('id', $pr->id)->update(['status' => 'ORDERED', 'order_no' => $orderNo, 'handler_user_id' => $userId, 'updated_at' => now()]);
        }
    }

    /** 建 / 取 billing 单（幂等键 = 市场订单号），返回收银台数据 */
    public function pay(object $order, bool $autoPay = false): ?array
    {
        if (! in_array($order->status, ['PENDING_PAY', 'TRANSFER_REVIEW'], true)) {
            throw MarketException::stateConflict((string) $order->status, ['PENDING_PAY'], '订单不是待支付状态');
        }
        $lines = DB::table('mkt_order_lines')->where('order_id', $order->id)->orderBy('line_no')->get();
        foreach ($lines as $l) { // 下单后版本被召回、又没有别的版本可装：别让客户付了钱装不上
            app(InstallGate::class)->assertLine($l);
        }
        $d = $this->billing->createOrder((int) $order->company_id, (int) $order->user_id, $this->billingBody($order, $lines->all(), $autoPay));
        $no = (string) ($d['order_no'] ?? '');
        if ($no !== '' && $order->billing_order_no !== $no
            && DB::table('mkt_orders')->where('id', $order->id)->whereIn('status', self::OPEN)->update(['billing_order_no' => $no, 'updated_at' => now()]) !== 1) {
            $now = DB::table('mkt_orders')->where('id', $order->id)->first();
            if ($now->status === 'CLOSED') {
                // 建单期间订单被关掉了：billing 那张单不能留着让客户付。这里没办成的，由 recheckClosed 接着做
                try {
                    $now->billing_order_no || $this->settleLate($now, $d);
                } catch (Throwable $e) {
                    Log::warning('market.late_bill_failed', ['order_no' => $order->order_no, 'error' => $e->getMessage()]);
                }
                throw MarketException::stateConflict('CLOSED', ['PENDING_PAY'], '订单已经关闭，请重新下单');
            }
        }
        if ($autoPay && $no !== '' && strtoupper((string) ($d['status'] ?? '')) === 'PENDING') {
            // MH5：自动续费单建好后立即代扣（只扣现金）；余额不足 billing 回 402，单子留着等企业手动付，到期前提醒照发
            try {
                $d = $this->billing->autoPay((int) $order->company_id, $no) + $d;
            } catch (MarketException $e) {
                Log::warning('market.auto_pay_failed', ['order_no' => $order->order_no, 'code' => $e->errorCode]);
            }
        }

        return ['billing_order_no' => $no, 'amount_cents' => (int) $order->pay_cents, 'status' => $d['status'] ?? null, 'cashier' => $d['cashier'] ?? $d];
    }

    /** MH1 建单体（经销制：每行 seller=1、开票方=1、RESALE） */
    public function billingBody(object $order, array $lines, bool $autoPay = false): array
    {
        $codes = DB::table('mkt_products')->whereIn('id', array_map(fn ($l) => $l->product_id, $lines))->pluck('code', 'id');

        return [
            'type' => $order->billing_type ?: 'MARKET', 'market_order_no' => $order->order_no, 'idempotency_key' => $order->order_no, 'ref_type' => 'MARKET_ORDER', 'ref_id' => $order->order_no,
            'company_id' => (int) $order->company_id, 'user_id' => (int) $order->user_id, 'amount_cents' => (int) $order->pay_cents, 'title' => mb_substr((string) $order->title, 0, 128),
            // billing 只对 auto_renew = true 的 MARKET_RENEW 单开放 auto-pay（MH5）
            'auto_renew' => $autoPay,
            'lines' => array_map(fn ($l) => [
                'line_no' => (int) $l->line_no, 'product_id' => (int) $l->product_id, 'product_code' => (string) ($codes[$l->product_id] ?? ''), 'sku_id' => (int) $l->sku_id,
                // 自营 / 伙伴用显式类型（MH.md §6.3）：自营行 owner_type = PLATFORM、不传 owner_partner_id；伙伴主体 id 可以是 1
                'title' => (string) $l->title, 'qty' => (int) $l->qty, 'owner_type' => Settlement::isPartnerLine($l) ? 'PARTNER' : 'PLATFORM',
                'owner_partner_id' => Settlement::isPartnerLine($l) ? (int) $l->owner_partner_id : null,
                'listing_role_id' => $l->listing_role_id !== null ? (int) $l->listing_role_id : null, 'settle_basis_cents' => Settlement::basis($l),
                'list_cents' => (int) $l->list_price_cents * (int) $l->qty, 'alloc_cents' => (int) $l->pay_cents, 'owned_deduct_cents' => (int) $l->owned_deduct_cents, // billing 的行分摊 = 这行实付（扣完券和已拥有抵扣），合计必须等于订单金额
                'discount_cents' => (int) $l->discount_cents, 'discount_bearer' => (string) $l->discount_bearer, 'subsidy_cents' => (int) $l->subsidy_cents,
                'coupon_cents' => (int) $l->coupon_cents, 'platform_borne_cents' => (int) $l->platform_borne_cents, 'pay_cents' => (int) $l->pay_cents,
                'commission_bp' => (int) $l->commission_bp, 'tax_code' => $l->tax_code, 'pricing_snapshot_id' => $l->pricing_snapshot_id, 'bundle_group' => $l->bundle_group,
                'bundle_product_id' => $l->bundle_product_id !== null ? (int) $l->bundle_product_id : null, 'bundle_id' => $l->bundle_product_id !== null ? (int) $l->bundle_product_id : null,
                'fulfill_type' => (string) $l->fulfill_type, 'depends_on_line_no' => $l->depends_on_line_no !== null ? (int) $l->depends_on_line_no : null,
                // 经销制：卖方、开票方固定平台（billing 忽略 seller_partner_id / invoice_issuer_id）；撮合行卖方、开票方是伙伴本人
                'settle_mode' => (string) $l->settle_mode, 'payee_id' => (string) $l->payee_id,
            ] + ($l->settle_mode === 'MARKETPLACE'
                ? ['seller_type' => 'PARTNER', 'seller_partner_id' => (int) $l->seller_partner_id, 'invoice_issuer_type' => 'PARTNER', 'invoice_issuer_id' => (int) $l->invoice_issuer_id]
                : ['seller_type' => 'PLATFORM', 'invoice_issuer_type' => 'PLATFORM']) + \App\Modules\Distribution\Services\Distribution::billingFields($l) + [ // 官网 Q4：MH1 追加 product_kind / 分销字段
            ], $lines),
        ];
    }

    /**
     * billing 回调（MH2，形状见 billing MarketOrderService::notify）：
     *   {event_key, order_no(billing), market_order_no, type, status: PAID|CLOSED|CANCELLED|REFUNDED|REFUND_REJECTED, company_id, amount_cents, paid_cents, paid{...}, paid_at,
     *    退款另有 refund_no, refund_cents, refunded_cents, refund_to, refund_lines, after_sale_no, reason_kind}
     * 回调体只当通知：订单先反查 billing 订单，退款先反查 billing 退款列表，以反查结果为准。重复回调（同 event_key）靠各自的 CAS 幂等。
     */
    public function onBillingCallback(array $d): array
    {
        $status = strtoupper((string) ($d['status'] ?? ''));
        $order = $this->findByAnyNo((string) ($d['market_order_no'] ?? $d['ref_id'] ?? ''), (string) ($d['order_no'] ?? ''));
        if (! empty($d['refund_no']) || ! empty($d['refund_key']) || in_array($status, ['REFUNDED', 'REFUND_REJECTED'], true)) {
            return $this->onRefundCallback($order, $d);
        }
        if ($order === null) {
            throw MarketException::orderNotFound();
        }
        $verified = $this->billing->getOrder((int) $order->company_id, (string) ($order->billing_order_no ?: ($d['order_no'] ?? $order->order_no)));
        $this->assertBillingMatches($order, $verified);
        $bs = strtoupper((string) ($verified['status'] ?? ''));
        if ($bs === 'PAID' || $bs === 'COMPLETED' || $bs === 'SUCCESS') {
            $this->markPaid($order, $verified, 'callback');
        } elseif (in_array($bs, self::BILL_CLOSED, true)) {
            $this->closeLocal($this->keepBillingNo($order, $verified), '支付单已关闭（'.$bs.'）', 0);
        } else {
            $this->syncPayWindow($order, $verified);
        }

        return ['order_no' => $order->order_no, 'status' => DB::table('mkt_orders')->where('id', $order->id)->value('status')];
    }

    /** 退款回调：按 refund_no 反查 billing 退款列表（找不到 refund_no 时用幂等键 = refund_key 对），以 billing 的状态为准 */
    private function onRefundCallback(?object $order, array $d): array
    {
        $refundNo = (string) ($d['refund_no'] ?? '');
        $r = $refundNo !== '' ? DB::table('mkt_refunds')->where('billing_refund_no', $refundNo)->first() : null;
        $order ??= $r !== null ? DB::table('mkt_orders')->where('order_no', $r->order_no)->first() : null;
        if ($order === null || ! $order->billing_order_no) {
            throw MarketException::orderNotFound();
        }
        $items = (array) ($this->billing->refunds((int) $order->company_id, (string) $order->billing_order_no)['items'] ?? []);
        $hit = collect($items)->first(fn ($x) => $refundNo !== '' && ($x['refund_no'] ?? '') === $refundNo)
            ?? ($r !== null ? collect($items)->first(fn ($x) => ($x['idempotency_key'] ?? '') === $r->refund_key) : null)
            ?? (! empty($d['refund_key']) ? collect($items)->first(fn ($x) => ($x['idempotency_key'] ?? '') === $d['refund_key']) : null);
        if ($hit === null) {
            throw MarketException::notFound('billing 没有这笔退款');
        }
        $key = (string) ($hit['idempotency_key'] ?? '');
        $local = DB::table('mkt_refunds')->where('refund_key', $key)->where('order_no', $order->order_no)->first();
        if ($local === null) {
            // 不是 market 发起的退款（例如平台在 billing 直接退）：只记日志，不动授权
            Log::warning('market.refund_unknown', ['order_no' => $order->order_no, 'refund_no' => $hit['refund_no'] ?? null]);

            return ['order_no' => $order->order_no, 'refund_no' => $hit['refund_no'] ?? null, 'status' => 'IGNORED'];
        }
        if ($local->billing_refund_no === null && ! empty($hit['refund_no'])) {
            DB::table('mkt_refunds')->where('id', $local->id)->update(['billing_refund_no' => $hit['refund_no']]);
        }

        return $this->onRefundResult($key, (string) ($hit['refund_no'] ?? ''), strtoupper((string) ($hit['status'] ?? '')), $hit);
    }

    private function findByAnyNo(string $marketNo, string $billingNo): ?object
    {
        if ($marketNo !== '' && ($o = DB::table('mkt_orders')->where('order_no', $marketNo)->first())) {
            return $o;
        }
        if ($billingNo !== '') {
            return DB::table('mkt_orders')->where('billing_order_no', $billingNo)->first() ?? DB::table('mkt_orders')->where('order_no', $billingNo)->first();
        }

        return null;
    }

    /** 反查结果必须对得上：企业、ref_id、金额 */
    private function assertBillingMatches(object $order, array $v): void
    {
        $ref = (string) ($v['ref_id'] ?? $order->order_no);
        $cid = (int) ($v['company_id'] ?? $order->company_id);
        $amount = (int) ($v['amount_cents'] ?? $order->pay_cents);
        if ($ref !== $order->order_no || $cid !== (int) $order->company_id || $amount !== (int) $order->pay_cents) {
            Log::error('market.billing_mismatch', ['order_no' => $order->order_no, 'billing' => array_intersect_key($v, array_flip(['order_no', 'ref_id', 'company_id', 'amount_cents', 'status']))]);
            throw new MarketException('BILLING_MISMATCH', 'billing 订单与市场订单不一致，已拦截', 409);
        }
    }

    /** 已付（CAS 幂等）→ 履约。$v 是 billing 反查结果或 0 元订单的本地结果 */
    public function markPaid(object $order, array $v, string $via): void
    {
        // billing presentOrder 的 paid_cents 只含现金 + 赠送金，专项钱包另给 paid_typed_cents
        $paid = (int) ($v['paid_cents'] ?? $order->pay_cents) + (int) ($v['paid_typed_cents'] ?? 0);
        if ($paid < (int) $order->pay_cents) {
            Log::warning('market.paid_amount_short', ['order_no' => $order->order_no, 'paid' => $paid]);

            return;
        }
        // 本地还没有单号的一起补上：没有单号以后就退不了款（refund 会当成 0 元单只改本地）
        $no = $order->billing_order_no ? '' : (string) ($v['order_no'] ?? '');
        $won = DB::table('mkt_orders')->where('id', $order->id)->whereIn('status', ['PENDING_PAY', 'TRANSFER_REVIEW', 'CLOSED', 'PAID'])->whereNull('paid_at')
            ->update(($no !== '' ? ['billing_order_no' => $no] : []) + ['status' => 'PAID', 'paid_cents' => $paid, 'paid_at' => Clock::toDb($v['paid_at'] ?? null) ?? Clock::ts(), 'closed_at' => null, 'close_reason' => null, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
        if ($won !== 1) {
            return; // 已处理过
        }
        // 以行的实际状态为准：$order 可能是关单之前读的
        if (DB::table('mkt_order_lines')->where('order_id', $order->id)->where('status', 'CLOSED')->exists()) {
            // 本地先关、billing 却收到了款（billing 关单前会锁行判断，正常不会发生）
            // 钱已经收了就照常开通：行跟着恢复（关单时是从 CREATED 直接改成 CLOSED 的）。券在关单时已退回，不再占用
            Log::error('market.paid_after_close', ['order_no' => $order->order_no]);
            DB::table('mkt_order_lines')->where('order_id', $order->id)->where('status', 'CLOSED')->update(['status' => 'CREATED', 'updated_at' => now()]);
        }
        DB::table('mkt_order_logs')->insert(['order_no' => $order->order_no, 'from' => $order->status, 'to' => 'PAID', 'reason' => '支付成功（'.$via.'）', 'created_at' => now()]);
        $this->promo->commit((string) $order->order_no);
        foreach (DB::table('mkt_order_lines')->where('order_id', $order->id)->get() as $l) {
            if ((int) $l->pay_cents > 0 && $l->bundle_group === null) {
                DB::table('mkt_deal_prices')->insertOrIgnore(['sku_id' => $l->sku_id, 'price_cents' => intdiv((int) $l->alloc_cents, max(1, (int) $l->qty)), 'order_no' => $order->order_no, 'dealt_at' => Clock::ts()]);
            }
        }
        if ($order->cart_id) {
            $skus = DB::table('mkt_order_lines')->where('order_id', $order->id)->pluck('sku_id')->all();
            DB::table('mkt_cart_items')->where('cart_id', $order->cart_id)->whereIn('sku_id', $skus)->delete();
        }
        MarketEvents::emit('market.order.paid', ['order_no' => $order->order_no, 'company_id' => (int) $order->company_id, 'pay_cents' => (int) $order->pay_cents], 'paid:'.$order->order_no);
        $this->fulfil((string) $order->order_no);
    }

    /** 按行分派履约：依赖未满足的行进 PENDING，等依赖行交付后再开工；某一行出错不影响后面的行。可重复调用，已开通的行会跳过 */
    public function fulfil(string $orderNo): void
    {
        $order = DB::table('mkt_orders')->where('order_no', $orderNo)->first();
        if ($order === null || ! in_array($order->status, ['PAID', 'FULFILLING', 'PARTIAL', 'DELIVERED'], true)) {
            return;
        }
        foreach (DB::table('mkt_order_lines')->where('order_id', $order->id)->orderBy('line_no')->get() as $l) {
            $this->startLine($l, $order);
        }
    }

    /**
     * 开通一行。一行出错只影响这一行：记成 INSTALL_FAILED（没有 task_id），走安装失败那套自动重试 → 通知 → 48 小时退款。
     * 同一行同时只有一个进程在开通：先占住 next_retry_at（占用期 10 分钟），进程中途死掉的，占用过期后由 TradeSweeper::openPaid 接着做。
     */
    public function startLine(object $l, object $order): void
    {
        try {
            $l = DB::table('mkt_order_lines')->where('id', $l->id)->first();
            if ($l === null || ! in_array($l->status, ['CREATED', 'PENDING'], true)) {
                return;
            }
            if ($l->owned_license_id !== null && (int) $l->pay_cents === 0 && (int) $l->owned_deduct_cents >= 0 && $l->status === 'CREATED') {
                $this->lines->mark((int) $l->id, 'OWNED', ['license_id' => (int) $l->owned_license_id, 'reason' => '凑单抵扣：已拥有']);

                return;
            }
            if ($l->depends_on_line_no !== null) {
                $dep = DB::table('mkt_order_lines')->where('order_id', $l->order_id)->where('line_no', $l->depends_on_line_no)->value('status');
                if (! in_array($dep, self::DEP_READY, true)) {
                    if ($l->status === 'CREATED') {
                        $this->lines->mark((int) $l->id, 'PENDING', ['reason' => '等待第 '.$l->depends_on_line_no.' 行交付']);
                    }
                    if (in_array($dep, ['INSTALL_FAILED', 'BLOCKED'], true)) { // 前一行在这一行进入等待之前就失败了，失败事件带不到这里
                        $this->lines->mark((int) $l->id, 'BLOCKED', ['reason' => '依赖的第 '.$l->depends_on_line_no.' 行没有成功']);
                    }

                    return;
                }
            }
            $f = Fulfillers::get((string) $l->fulfill_type);
            if ($f === null) {
                if ($l->status === 'CREATED') {
                    $this->lines->mark((int) $l->id, 'PENDING', ['reason' => '履约处理器未上线：'.$l->fulfill_type]);
                }

                return;
            }
            $lease = Clock::now()->addMinutes(self::OPEN_LEASE_MINUTES)->format('Y-m-d H:i:s');
            $won = DB::table('mkt_order_lines')->where('id', $l->id)->whereIn('status', ['CREATED', 'PENDING'])
                ->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', Clock::ts()))->update(['next_retry_at' => $lease, 'updated_at' => now()]);
            if ($won !== 1) {
                return; // 别的进程正在开通这一行
            }
            $f->start(DB::table('mkt_order_lines')->where('id', $l->id)->first(), $order);
            DB::table('mkt_order_lines')->where('id', $l->id)->where('next_retry_at', $lease)->where('status', '<>', 'INSTALL_FAILED')->update(['next_retry_at' => null]);
        } catch (Throwable $e) {
            $this->openFailed($l, $order, $e);
        }
    }

    private function openFailed(?object $l, object $order, Throwable $e): void
    {
        Log::error('market.fulfil_failed', ['order_no' => $order->order_no, 'line_no' => $l->line_no ?? null, 'code' => $e instanceof MarketException ? $e->errorCode : $e::class, 'error' => $e->getMessage()]);
        if ($l === null) {
            return;
        }
        try {
            $cur = DB::table('mkt_order_lines')->where('id', $l->id)->first();
            if ($cur !== null && in_array($cur->status, ['CREATED', 'PENDING'], true)) {
                app(\App\Modules\License\Services\Installations::class)->failLine($cur, '开通失败：'.$e->getMessage());
            } elseif ($cur !== null && $cur->status === 'REFUNDED') {
                Fulfillers::get((string) $cur->fulfill_type)?->onRefund($cur, 0, '开通过程中已退款'); // 开通到一半被退款：把已发出的收回
            }
            // 其他状态 = 这一行已经开通了，出错的是后面的通知之类，不算失败
        } catch (Throwable $x) {
            Log::error('market.fulfil_mark_failed', ['order_no' => $order->order_no, 'line_no' => $l->line_no, 'error' => $x->getMessage()]); // 占用过期后 openPaid 会再来
        }
    }

    /** 付款后没开通成功的行（没有 task_id）再开通一次，返回开通后的行状态。行锁 + 状态判断，连点只有一次生效 */
    public function reopenLine(object $line, string $reason, bool $auto = false): string
    {
        DB::transaction(function () use ($line, $reason, $auto) {
            $l = DB::table('mkt_order_lines')->where('id', $line->id)->lockForUpdate()->first();
            if ($l === null || $l->status !== 'INSTALL_FAILED' || $l->task_id) {
                throw MarketException::stateConflict((string) ($l->status ?? 'NONE'), ['INSTALL_FAILED'], '已经在处理了，请刷新后看结果');
            }
            if ($l->aftersale_open) {
                throw MarketException::stateConflict('AFTERSALE_OPEN', [], '这一项正在售后处理中，不能重试');
            }
            if (\App\Modules\License\Services\InstallRecovery::refunding($l)) {
                throw MarketException::stateConflict('REFUNDING', [], '这一项正在退款，不能重试');
            }
            $this->lines->mark((int) $l->id, 'PENDING', ['next_retry_at' => null, 'retry_count' => (int) $l->retry_count + ($auto ? 1 : 0), 'reason' => $reason]);
        });
        $this->startLine($line, DB::table('mkt_orders')->where('id', $line->order_id)->first());

        return (string) DB::table('mkt_order_lines')->where('id', $line->id)->value('status');
    }

    /**
     * 买家取消 / 超时关单：先问 billing 关单，billing 说已付就转履约。
     * $onlyExpired（定时任务用）：billing 会再判一次有没有到期、回单是不是在审；它说不能关就不关，只把期限同步过来。
     */
    public function close(object $order, string $reason, int $operatorId = 0, bool $onlyExpired = false): string
    {
        if (! in_array($order->status, ['PENDING_PAY', 'TRANSFER_REVIEW'], true)) {
            throw MarketException::stateConflict((string) $order->status, ['PENDING_PAY', 'TRANSFER_REVIEW'], '只有待支付的订单能取消');
        }
        if (! $order->billing_order_no) {
            $order = $this->findBillingNo($order); // 问不清楚会抛错：不关、不退券，下次再来
            if (! in_array($order->status, self::OPEN, true)) {
                return $order->status === 'CLOSED' ? 'CLOSED' : 'PAID'; // 查的时候别的进程已经处理完
            }
        }
        if ($order->billing_order_no) {
            try {
                $this->billing->closeOrder((int) $order->company_id, (string) $order->billing_order_no, $reason, $onlyExpired);
            } catch (MarketException $e) {
                // 已付 / 状态冲突：以 billing 实际状态为准
                $v = $this->billing->getOrder((int) $order->company_id, (string) $order->billing_order_no);
                if (in_array(strtoupper((string) ($v['status'] ?? '')), ['PAID', 'COMPLETED', 'SUCCESS'], true)) {
                    $this->assertBillingMatches($order, $v);
                    $this->markPaid($order, $v, 'close-check');

                    return 'PAID';
                }
                if ($onlyExpired && $e->errorCode === 'ORDER_NOT_EXPIRED') {
                    return (string) $this->syncPayWindow($order, $v)->status;
                }
                if (! in_array(strtoupper((string) ($v['status'] ?? '')), ['CLOSED', 'CANCELLED', 'EXPIRED'], true)) {
                    throw $e; // billing 那张单还能付，本地不能先关
                }
            }
        }
        if (! $this->closeLocal($order, $reason, $operatorId)) {
            $now = DB::table('mkt_orders')->where('id', $order->id)->first();
            if (in_array($now->status, self::OPEN, true)) {
                return $this->close($now, $reason, $operatorId, $onlyExpired); // 刚查完「没有」，建单应答就到了：带着单号重来
            }

            return $now->status === 'CLOSED' ? 'CLOSED' : 'PAID';
        }

        return 'CLOSED';
    }

    /** 建单应答丢了，本地没有 billing 单号：按市场订单号（建单幂等键）反查一次。null = billing 明确没有这张单；问不清楚一律抛错 */
    private function lookupBilling(object $order): ?array
    {
        if ((int) $order->pay_cents <= 0) {
            return null; // 0 元单不建 billing 单
        }
        $v = $this->billing->findByMarketNo((int) $order->company_id, (string) $order->order_no);
        if ($v === null) {
            return null;
        }
        $this->assertBillingMatches($order, $v);

        return $v;
    }

    /** 没有单号的待付订单：查到就存回，返回最新的订单；billing 明确没有时原样返回 */
    private function findBillingNo(object $order): object
    {
        $v = $order->billing_order_no ? null : $this->lookupBilling($order);
        if ($v === null) {
            return $order;
        }
        Log::info('market.billing_no_recovered', ['order_no' => $order->order_no]);
        // 只给还没关的订单存：已关的要留给 recheckClosed 去关 billing 那张单
        DB::table('mkt_orders')->where('id', $order->id)->whereIn('status', self::OPEN)->whereNull('billing_order_no')->update(['billing_order_no' => (string) $v['order_no'], 'updated_at' => now()]);

        return DB::table('mkt_orders')->where('id', $order->id)->first();
    }

    /** billing 那边已有结果（付了 / 关了）时补存单号 */
    private function keepBillingNo(object $order, array $v): object
    {
        $no = (string) ($v['order_no'] ?? '');
        if (! $order->billing_order_no && $no !== '') {
            DB::table('mkt_orders')->where('id', $order->id)->whereNull('billing_order_no')->update(['billing_order_no' => $no, 'updated_at' => now()]);
            $order->billing_order_no = $no;
        }

        return $order;
    }

    /**
     * 本地已关、billing 却（迟到）有这张单：付了 → 照常开通；没付 → 把它也关掉。返回 false = 还没有结果。
     * 单号最后才存：中途出错的仍然没有单号，recheckClosed 下一轮会再处理。
     */
    private function settleLate(object $order, array $v): bool
    {
        $bs = strtoupper((string) ($v['status'] ?? ''));
        if (in_array($bs, self::BILL_PAID, true)) {
            $this->markPaid($order, $v, 'late-bill');

            return DB::table('mkt_orders')->where('id', $order->id)->whereNotNull('paid_at')->exists();
        }
        if (! in_array($bs, self::BILL_CLOSED, true)) {
            if ($bs !== 'PENDING' || ! empty($v['transfer_reviewing'])) {
                return false; // 回单在审：钱可能已经转了，等审核结果，通过了就照常开通
            }
            $this->billing->closeOrder((int) $order->company_id, (string) $v['order_no'], '市场订单已关闭');
        }
        Log::warning('market.late_bill_closed', ['order_no' => $order->order_no]);
        $this->keepBillingNo($order, $v);

        return true;
    }

    /** 关单时 billing 还没有单的订单，之后一段时间继续反查：第 1 小时每轮都查，之后每 30 分钟一次 */
    private function recheckClosed(array &$stats): void
    {
        $at = fn (int $minutes) => Clock::now()->subMinutes($minutes)->format('Y-m-d H:i:s');
        $rows = DB::table('mkt_orders')->where('status', 'CLOSED')->whereNull('billing_order_no')->where('pay_cents', '>', 0)->where('closed_at', '>=', $at(self::LATE_BILL_HOURS * 60))
            ->where(fn ($q) => $q->where('closed_at', '>=', $at(60))->orWhere('updated_at', '<=', $at(30)))->orderBy('updated_at')->orderBy('id')->limit(50)->get();
        foreach ($rows as $o) {
            try {
                $v = $this->lookupBilling($o);
                if ($v !== null && $this->settleLate($o, $v)) {
                    $stats['late']++;

                    continue;
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::warning('market.late_bill_failed', ['order_no' => $o->order_no, 'error' => $e->getMessage()]);
                if ($e instanceof MarketException && $e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                    return; // billing 连不上，这一轮不用再问了
                }
            }
            DB::table('mkt_orders')->where('id', $o->id)->where('status', 'CLOSED')->update(['updated_at' => now()]); // 排到队尾
        }
    }

    /** 只关本地。$order 上没有 billing 单号的，落库时必须仍然没有（防止刚查完就存进了单号）。返回 false = 没关成，状态或单号已经变了 */
    private function closeLocal(object $order, string $reason, int $operatorId): bool
    {
        $won = DB::table('mkt_orders')->where('id', $order->id)->whereIn('status', self::OPEN)->when(! $order->billing_order_no, fn ($q) => $q->whereNull('billing_order_no'))
            ->update(['status' => 'CLOSED', 'closed_at' => Clock::ts(), 'close_reason' => mb_substr($reason, 0, 255), 'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
        if ($won !== 1) {
            return false;
        }
        DB::table('mkt_order_lines')->where('order_id', $order->id)->where('status', 'CREATED')->update(['status' => 'CLOSED', 'updated_at' => now()]);
        DB::table('mkt_order_logs')->insert(['order_no' => $order->order_no, 'from' => $order->status, 'to' => 'CLOSED', 'reason' => mb_substr($reason, 0, 255), 'operator_id' => $operatorId ?: null, 'created_at' => now()]);
        $this->promo->release((string) $order->order_no);
        if ($order->purchase_request_id) {
            DB::table('mkt_purchase_requests')->where('id', $order->purchase_request_id)->where('status', 'ORDERED')->update(['status' => 'APPROVED', 'order_no' => null, 'updated_at' => now()]);
        }

        return true;
    }

    /**
     * 未付的单：付款期限和转账状态跟着 billing 走（$v = 反查结果），返回同步后的订单。
     *   选了对公转账、还没交回单（或回单被驳回） → 仍是 PENDING_PAY，期限变成 billing 给的长期限，可以继续转账，也可以改用余额付；
     *   回单在审 → TRANSFER_REVIEW。
     */
    private function syncPayWindow(object $order, array $v): object
    {
        $bs = strtoupper((string) ($v['status'] ?? ''));
        $legacy = in_array($bs, ['TRANSFER_REVIEW', 'AWAITING_TRANSFER', 'TRANSFER_PENDING'], true);
        if ((! $legacy && $bs !== 'PENDING') || ! in_array($order->status, self::OPEN, true)) {
            return $order; // 本地已关的不会因为一条通知又变回待付
        }
        $reviewing = $legacy || ! empty($v['transfer_reviewing']);
        $open = $reviewing || ! empty($v['transfer_open']);
        $deadline = Clock::toDb($v['expires_at'] ?? null)
            ?? ($open ? Clock::parse((string) $order->created_at)->addDays((int) config('market.trade.transfer_keep_days', 7))->format('Y-m-d H:i:s') : $order->pay_deadline_at);
        $status = $reviewing ? 'TRANSFER_REVIEW' : (array_key_exists('transfer_reviewing', $v) ? 'PENDING_PAY' : (string) $order->status);
        $channel = $open ? 'TRANSFER' : $order->pay_channel;
        if ($status === $order->status && $channel === $order->pay_channel && (string) $deadline === (string) $order->pay_deadline_at) {
            return $order;
        }
        $n = DB::table('mkt_orders')->where('id', $order->id)->where('status', $order->status)
            ->update(['status' => $status, 'pay_channel' => $channel, 'pay_deadline_at' => $deadline, 'updated_at' => now()]);
        if ($n === 1 && ($status !== $order->status || $channel !== $order->pay_channel)) {
            DB::table('mkt_order_logs')->insert(['order_no' => $order->order_no, 'from' => $order->status, 'to' => $status,
                'reason' => $reviewing ? '已上传转账回单，等平台核对' : ($order->status === 'TRANSFER_REVIEW' ? '转账回单没通过，请重新上传' : '选了对公转账，订单保留到 '.substr((string) $deadline, 0, 16)), 'created_at' => now()]);
        }

        return DB::table('mkt_orders')->where('id', $order->id)->first();
    }

    /**
     * 退款（MH3 按行部分退、退回企业余额，按付款时的构成由 billing 拆）。$lines：[{line_no, amount_cents, revoke?, uninstall?}]
     * 0 元 / 退 0 元直接本地生效；否则建 mkt_refunds（refund_key 幂等）并提交 billing，结果走回调。
     */
    /** $approverId > 0：market 这边已两人审核（发起人 $operatorId ≠ 审批人），billing 直接执行；否则 billing 停在待审，由平台在 billing 审批（MH.md §3 第 2 条） */
    public function refund(object $order, array $lines, string $reason, string $refundKey, string $source, ?int $sourceId, int $operatorId, string $responsible = 'PARTNER', int $approverId = 0, string $category = ''): array
    {
        RefundSwitches::assertKnown($category); // 开关在各个入口、改状态之前判断；这里只防新入口忘了接
        $amount = 0;
        $plan = [];
        foreach ($lines as $r) {
            $l = DB::table('mkt_order_lines')->where('order_id', $order->id)->where('line_no', (int) $r['line_no'])->first() ?? throw MarketException::orderNotFound();
            $left = (int) $l->pay_cents - (int) $l->refunded_cents;
            $amt = (int) ($r['amount_cents'] ?? $left);
            if ($amt < 0 || $amt > $left) {
                throw MarketException::validation(['amount_cents' => ['第 '.$l->line_no.' 行最多可退 ¥'.number_format($left / 100, 2)]]);
            }
            $amount += $amt;
            $plan[] = ['line_no' => (int) $l->line_no, 'amount_cents' => $amt, 'revoke' => (bool) ($r['revoke'] ?? true), 'uninstall' => (bool) ($r['uninstall'] ?? true)]
                + (! empty($r['returned']) ? ['returned' => true] : []);
        }
        $existing = DB::table('mkt_refunds')->where('refund_key', $refundKey)->first();
        if ($existing === null) {
            try {
                DB::table('mkt_refunds')->insert(['refund_key' => $refundKey, 'order_no' => $order->order_no, 'company_id' => $order->company_id, 'source' => $source, 'source_id' => $sourceId,
                    'lines' => json_encode($plan), 'amount_cents' => $amount, 'reason' => mb_substr($reason, 0, 255), 'responsible' => $responsible, 'status' => 'PENDING',
                    'operator_id' => $operatorId, 'approver_id' => $approverId > 0 && $approverId !== $operatorId ? $approverId : null, 'category' => $category, 'created_at' => now(), 'updated_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                // 同一个退款键同时来了两次：用先落库的那条往下走（billing 按同一个键只退一次）
            }
            $existing = DB::table('mkt_refunds')->where('refund_key', $refundKey)->first();
        }
        if ($amount === 0 || ! $order->billing_order_no) {
            $this->applyRefund($existing);

            return ['refund_key' => $refundKey, 'status' => 'SUCCESS', 'amount_cents' => $amount];
        }

        return $this->submitRefund($existing);
    }

    /** 提交 / 重试提交 billing 退款（PENDING / FAILED 状态才提交） */
    public function submitRefund(object $r): array
    {
        if (! in_array($r->status, ['PENDING', 'FAILED'], true)) {
            return ['refund_key' => $r->refund_key, 'status' => $r->status, 'amount_cents' => (int) $r->amount_cents];
        }
        $order = DB::table('mkt_orders')->where('order_no', $r->order_no)->first();
        $prep = app(RefundPrep::class);
        if ($prep->needed($order, Clock::decode($r->lines))) { // 先停用授权再提交；已经两个人批过的，卸载干净才送去退钱
            $prep->hold((int) $r->id, $r->approver_id !== null || in_array($r->category, RefundPrep::NEVER_INSTALLED, true));
            if ($r->approver_id !== null && $prep->advance((int) $r->id)->phase !== 'CLEAN') {
                DB::table('mkt_refunds')->where('id', $r->id)->whereIn('status', ['PENDING', 'FAILED'])->update(['status' => 'PENDING', 'error' => null, 'updated_at' => now()]);

                return ['refund_key' => $r->refund_key, 'status' => 'PENDING', 'amount_cents' => (int) $r->amount_cents];
            }
        }
        if ($r->approver_id !== null && ! $prep->claimSend((int) $r->id)) { // 刚被平台撤销，或者已经办完：不送
            $r = DB::table('mkt_refunds')->where('id', $r->id)->first();

            return ['refund_key' => $r->refund_key, 'status' => $r->status, 'amount_cents' => (int) $r->amount_cents];
        }
        try {
            $lines = array_values(array_filter(array_map(fn ($x) => ['line_no' => (int) $x['line_no'], 'amount_cents' => (int) $x['amount_cents']], Clock::decode($r->lines)), fn ($x) => $x['amount_cents'] > 0));
            $d = $this->billing->refund((int) $order->company_id, (string) $order->billing_order_no, array_filter([
                'idempotency_key' => $r->refund_key, 'lines' => $lines, 'reason' => $r->reason, 'reason_kind' => $r->source,
                'after_sale_no' => $r->source === 'AFTERSALE' ? (string) DB::table('mka_after_sales')->where('id', (int) $r->source_id)->value('as_no') : null,
                'operator_id' => (int) $r->operator_id, 'approver_id' => $r->approver_id !== null ? (int) $r->approver_id : null,
            ], fn ($v) => $v !== null && $v !== ''));
        } catch (MarketException $e) {
            $again = in_array($e->errorCode, ['UPSTREAM_UNAVAILABLE', 'REFUND_PREPARING', 'REFUND_VERIFY_UNAVAILABLE'], true); // 过一会儿再送
            DB::table('mkt_refunds')->where('id', $r->id)->whereNotIn('status', ['SUCCESS', 'REJECTED'])->update(['status' => $again ? 'PENDING' : 'FAILED', 'error' => $e->errorCode.': '.$e->getMessage(), 'updated_at' => now()]);
            if (! $again) {
                $prep->release((int) $r->id); // 钱没退成：恢复使用。再提交时重新停用
            }
            throw $again && $e->errorCode !== 'UPSTREAM_UNAVAILABLE' ? new MarketException('UPSTREAM_UNAVAILABLE', $e->getMessage(), 503) : $e;
        }
        $st = strtoupper((string) ($d['status'] ?? 'SUBMITTED'));
        // billing 可能在本请求返回前已回调 market 并把退款推到 SUCCESS：只从 PENDING / FAILED 推进到 SUBMITTED，不能把 SUCCESS 改回去（否则下面 applyRefund 的 CAS 会再赢一次 → 退款金额记两遍）
        DB::table('mkt_refunds')->where('id', $r->id)->whereIn('status', ['PENDING', 'FAILED'])->update(['status' => 'SUBMITTED', 'error' => null, 'updated_at' => now()]);
        DB::table('mkt_refunds')->where('id', $r->id)->whereNull('billing_refund_no')->update(['billing_refund_no' => $d['refund_no'] ?? null]);
        if (in_array($st, ['SUCCESS', 'REFUNDED', 'DONE'], true)) {
            $this->onRefundResult((string) $r->refund_key, (string) ($d['refund_no'] ?? ''), 'SUCCESS', $d);
        }

        return ['refund_key' => $r->refund_key, 'status' => in_array($st, ['SUCCESS', 'REFUNDED', 'DONE'], true) ? 'SUCCESS' : 'SUBMITTED', 'refund_no' => $d['refund_no'] ?? null, 'amount_cents' => (int) $r->amount_cents];
    }

    public function onRefundResult(string $refundKey, string $refundNo, string $status, array $d = []): array
    {
        $r = $refundKey !== '' ? DB::table('mkt_refunds')->where('refund_key', $refundKey)->first() : ($refundNo !== '' ? DB::table('mkt_refunds')->where('billing_refund_no', $refundNo)->first() : null);
        if ($r === null) {
            throw MarketException::notFound('退款单不存在');
        }
        $st = match (true) {
            in_array($status, ['SUCCESS', 'REFUNDED', 'DONE', 'COMPLETED'], true) => 'SUCCESS',
            in_array($status, ['FAILED', 'ERROR'], true) => 'FAILED',
            in_array($status, ['REJECTED', 'REFUND_REJECTED'], true) => 'REJECTED',
            default => 'PROCESSING',
        };
        if ($r->status === 'SUCCESS') {
            return ['refund_key' => $r->refund_key, 'status' => 'SUCCESS'];
        }
        if ($st === 'SUCCESS') {
            $this->applyRefund($r);
        } else {
            DB::table('mkt_refunds')->where('id', $r->id)->update(['status' => $st, 'billing_refund_no' => $refundNo ?: $r->billing_refund_no, 'error' => $d['message'] ?? null, 'updated_at' => now()]);
            in_array($st, ['FAILED', 'REJECTED'], true) && app(RefundPrep::class)->release((int) $r->id);
            MarketEvents::emit('trade.refund.result', ['refund_key' => $r->refund_key, 'order_no' => $r->order_no, 'status' => $st, 'source' => $r->source, 'source_id' => $r->source_id],
                'rr:'.$r->refund_key.':'.$st.':'.bin2hex(random_bytes(3)));
        }

        return ['refund_key' => $r->refund_key, 'status' => $st];
    }

    /** 退款成功：改行、收授权、卸载、冲回结算、关义务（幂等：mkt_refunds CAS 到 SUCCESS） */
    public function applyRefund(object $r): void
    {
        $won = DB::table('mkt_refunds')->where('id', $r->id)->where('status', '<>', 'SUCCESS')->update(['status' => 'SUCCESS', 'updated_at' => now()]);
        if ($won !== 1) {
            return;
        }
        $order = DB::table('mkt_orders')->where('order_no', $r->order_no)->first();
        $cleaned = DB::table('mkt_refunds')->where('id', $r->id)->value('phase') === 'CLEAN'; // 退钱前已经卸载干净，不用再派卸载
        $total = 0;
        foreach (Clock::decode($r->lines) as $p) {
            $l = DB::table('mkt_order_lines')->where('order_id', $order->id)->where('line_no', $p['line_no'])->first();
            if ($l === null) {
                continue;
            }
            $amt = (int) $p['amount_cents'];
            $total += $amt;
            // 直接在库里累加：两笔退款同时到账时，先读后写会少记一笔
            DB::table('mkt_order_lines')->where('id', $l->id)->increment('refunded_cents', $amt, ['updated_at' => now()]);
            $l = DB::table('mkt_order_lines')->where('id', $l->id)->first();
            $refunded = (int) $l->refunded_cents;
            // K3 组合部分退：退回的子项（returned）钱只退一部分，但整行退货、收授权
            $full = ($refunded >= (int) $l->pay_cents || ! empty($p['returned'])) && ($p['revoke'] ?? true);
            if (! in_array($l->status, ['REFUNDED', 'OWNED', 'CLOSED'], true)) {
                $this->lines->mark((int) $l->id, $full ? 'REFUNDED' : 'PART_REFUNDED', ['reason' => $r->reason]);
            }
            $f = Fulfillers::get((string) $l->fulfill_type);
            if ($f !== null && ($p['revoke'] ?? true)) {
                $f->onRefund(DB::table('mkt_order_lines')->where('id', $l->id)->first(), $amt, (string) $r->reason);
            }
            MarketEvents::emit('trade.line.refunded', ['order_no' => $order->order_no, 'line_no' => (int) $l->line_no, 'line_id' => (int) $l->id, 'amount_cents' => $amt,
                'full' => $full, 'refund_key' => $r->refund_key, 'responsible' => $r->responsible, 'source' => $r->source, 'uninstall' => ! $cleaned && ($p['uninstall'] ?? true)], 'tlr:'.$r->refund_key.':'.$l->line_no);
        }
        DB::table('mkt_orders')->where('id', $order->id)->update(['refunded_cents' => DB::raw('refunded_cents + '.$total), 'updated_at' => now()]);
        $this->lines->refreshOrder((int) $order->id);
        MarketEvents::emit('trade.refund.result', ['refund_key' => $r->refund_key, 'order_no' => $r->order_no, 'status' => 'SUCCESS', 'source' => $r->source, 'source_id' => $r->source_id, 'amount_cents' => $total],
            'rr:'.$r->refund_key.':SUCCESS');
    }

    /** 兜底查单（每 5 分钟）：待支付单问 billing；超时关单；未完成的退款重提 */
    public function poll(): array
    {
        $stats = ['paid' => 0, 'closed' => 0, 'late' => 0, 'refunds' => 0, 'errors' => 0];
        $now = Clock::ts();
        foreach (DB::table('mkt_orders')->whereIn('status', ['PENDING_PAY', 'TRANSFER_REVIEW'])->orderBy('pay_deadline_at')->orderBy('id')->limit(200)->get() as $o) {
            try {
                $o = $this->findBillingNo($o);
                if ($o->billing_order_no) {
                    $v = $this->billing->getOrder((int) $o->company_id, (string) $o->billing_order_no);
                    $bs = strtoupper((string) ($v['status'] ?? ''));
                    if (in_array($bs, ['PAID', 'COMPLETED', 'SUCCESS'], true)) {
                        $this->assertBillingMatches($o, $v);
                        $this->markPaid($o, $v, 'poll');
                        $stats['paid']++;

                        continue;
                    }
                    if (in_array($bs, ['CLOSED', 'CANCELLED', 'EXPIRED'], true)) {
                        $this->closeLocal($o, '支付单已关闭（'.$bs.'）', 0); // 回调丢了也能对上
                        $stats['closed']++;

                        continue;
                    }
                    $o = $this->syncPayWindow($o, $v);
                    if ($o->status === 'TRANSFER_REVIEW') {
                        continue; // 回单在审：钱可能已经到了，过了期限也等平台审完
                    }
                }
                if ($o->pay_deadline_at !== null && $o->pay_deadline_at <= $now
                    && $this->close($o, $o->pay_channel === 'TRANSFER' ? '对公转账超过保留期限没有入账，自动关闭' : '超时未支付，自动关闭', 0, true) === 'CLOSED') {
                    $stats['closed']++;
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::warning('market.poll_order_failed', ['order_no' => $o->order_no, 'error' => $e->getMessage()]);
            }
        }
        $this->recheckClosed($stats);
        foreach (DB::table('mkt_refunds')->where('status', 'PENDING')->where('updated_at', '<=', Clock::now()->subMinutes(5)->format('Y-m-d H:i:s'))->limit(50)->get() as $r) {
            try {
                $this->submitRefund($r);
                $stats['refunds']++;
            } catch (Throwable) {
                $stats['errors']++;
            }
        }

        return $stats;
    }

    /** 买家视角的订单形状（行不含伙伴佣金 / 到手） */
    public static function shape(object $o, bool $withLines = true, bool $finance = true): array
    {
        $a = [
            'order_no' => $o->order_no, 'kind' => $o->kind, 'status' => $o->status, 'title' => $o->title, 'user_id' => (int) $o->user_id,
            'created_at' => $o->created_at, 'paid_at' => $o->paid_at, 'closed_at' => $o->closed_at, 'close_reason' => $o->close_reason,
            'delivered_at' => $o->delivered_at, 'completed_at' => $o->completed_at, 'pay_deadline_at' => $o->pay_deadline_at, 'billing_order_no' => $o->billing_order_no,
            'pay_channel' => $o->pay_channel,
            'failed_lines' => in_array($o->status, ['FULFILLING', 'PARTIAL'], true) ? DB::table('mkt_order_lines')->where('order_id', $o->id)->where('status', 'INSTALL_FAILED')->count() : 0,
        ];
        if ($finance) {
            $a += ['list_cents' => (int) $o->list_cents, 'discount_cents' => (int) $o->discount_cents, 'owned_deduct_cents' => (int) $o->owned_deduct_cents,
                'coupon_cents' => (int) $o->coupon_cents, 'pay_cents' => (int) $o->pay_cents, 'paid_cents' => (int) $o->paid_cents, 'refunded_cents' => (int) $o->refunded_cents];
        }
        if ($withLines) {
            $a['lines'] = DB::table('mkt_order_lines')->where('order_id', $o->id)->orderBy('line_no')->get()->map(fn ($l) => array_filter([
                'line_no' => (int) $l->line_no, 'product_id' => (int) $l->product_id, 'sku_id' => (int) $l->sku_id, 'title' => $l->title, 'product_type' => $l->product_type,
                'fulfill_type' => $l->fulfill_type, 'bundle_group' => $l->bundle_group, 'bundle_product_id' => $l->bundle_product_id, 'is_core' => (bool) $l->is_core,
                'depends_on_line_no' => $l->depends_on_line_no, 'status' => $l->status, 'license_id' => $l->license_id, 'task_id' => $l->task_id, 'qty' => (int) $l->qty,
                'install' => self::installInfo($l),
                'aftersale_open' => (bool) $l->aftersale_open, 'delivered_at' => $l->delivered_at, 'completed_at' => $l->completed_at,
                'list_price_cents' => $finance ? (int) $l->list_price_cents : null, 'alloc_cents' => $finance ? (int) $l->alloc_cents : null,
                'owned_deduct_cents' => $finance ? (int) $l->owned_deduct_cents : null, 'coupon_cents' => $finance ? (int) $l->coupon_cents : null,
                'pay_cents' => $finance ? (int) $l->pay_cents : null, 'refunded_cents' => $finance ? (int) $l->refunded_cents : null,
            ], fn ($v) => $v !== null))->all();
        }

        return $a;
    }

    /** 安装失败（或卡在安装中）的行：原因、下次自动重试、什么时候自动退款、现在能不能点重试 */
    private static function installInfo(object $l): ?array
    {
        if (! in_array($l->status, ['INSTALL_FAILED', 'INSTALLING'], true)) {
            return null;
        }
        $task = $l->task_id ? DB::table('lic_tasks')->where('task_id', $l->task_id)->value('status') : null;
        $failed = $l->status === 'INSTALL_FAILED';
        if (! $failed && ($task === 'RUNNING' || $task === null)) {
            return null; // 正常在装
        }
        $raw = $failed ? DB::table('mkt_order_logs')->where('order_no', $l->order_no)->where('line_no', $l->line_no)->where('to', 'INSTALL_FAILED')->orderByDesc('id')->value('reason') : null;
        $refund = $failed && $l->next_retry_at === null && $l->failed_at !== null ? Clock::parse((string) $l->failed_at)->addHours((int) config('market.trade.install_fail_refund_hours', 48))->format('Y-m-d H:i:s') : null;

        return [
            'reason' => $failed ? \App\Modules\License\Services\InstallFailure::explain($raw) : '安装没有正常结束，可以重试',
            // open = 付款后没开通成功（还没到安装这一步）；install = 安装失败
            'stage' => $l->task_id === null ? 'open' : 'install',
            'failed_at' => $l->failed_at, 'next_retry_at' => $failed ? $l->next_retry_at : null, 'auto_refund_at' => $refund,
            'can_retry' => ! $l->aftersale_open && ! \App\Modules\License\Services\InstallRecovery::refunding($l),
        ];
    }
}
