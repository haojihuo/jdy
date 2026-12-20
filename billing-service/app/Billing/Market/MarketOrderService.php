<?php

namespace App\Billing\Market;

use App\Billing\AlertService;
use App\Billing\FinanceService;
use App\Billing\Partner\PartnerOrderService;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 应用市场订单（product/15 §5.2 MH1 / MH2 / MH5 / MH9；M1 §3.4）。经销制：平台是卖方、收款方、开票方。
 *
 * 金额只信 market-service（定价引擎 + 订单快照）：market 带金额和行明细调内部建单，billing 只校验「各行分摊合计 = 订单金额」、
 * 撮合字段一期固定值、撮合开关。0 元订单不建 billing 单（market 自己处理）。幂等键 = 市场订单号（存 ext_idem_key = mkt:{市场单号}，
 * 加前缀是为了和伙伴订单的幂等键分开，不会撞）。
 *
 * 付款（企业在收银台付，POST /billing/orders/{no}/pay；或 market 代扣自动续费）：
 *   MAIN          赠送金（use_gift）+ 现金
 *   TYPED:PREPAID 伙伴预存款（C9：预存款能买任何市场商品；钱包规则 payable_order_types 含 MARKET）
 *   对公转账       POST /billing/orders/{no}/transfer 生成一张关联这张单的充值单（订单保留 7 天），平台审核入账后自动用现金付
 *   撮合行（settle_mode=MARKETPLACE）不能用任何余额付（M2 §5.6）
 * 付款时把实付按各行 alloc_cents 比例拆成「现金 / 赠送金 / 钱包」三份记在行上（尾差归最后一行），退款按行原路退就按它拆。
 * 记账：借 企业赠送金 / 企业现金（或类型化钱包）贷 平台收入，biz_type = MARKET_PAY。
 */
class MarketOrderService
{
    public const TYPES = ['MARKET', 'MARKET_RENEW', 'MARKET_ADDON', 'MARKET_PROMO'];

    public const TITLES = ['MARKET' => '应用市场订单', 'MARKET_RENEW' => '应用市场续费', 'MARKET_ADDON' => '应用市场加购', 'MARKET_PROMO' => '市场推广位'];

    public const REF_TYPE = 'MARKET_ORDER';

    /** 还能继续走下去的转账单：等回单 / 回单在审 / 回单被驳回可重传 */
    public const TRANSFER_OPEN = ['PENDING', 'SUBMITTED', 'REJECTED'];

    public function __construct(
        private readonly WalletService $wallets,
        private readonly PartnerOrderService $partnerOrders,
        private readonly MarketOutbox $outbox,
        private readonly AlertService $alerts,
    ) {}

    public static function isMarketType(?string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    public static function marketplaceEnabled(): bool
    {
        return (bool) config('billing.market.marketplace_enabled');
    }

    public static function assertMarketplace(): void
    {
        if (! self::marketplaceEnabled()) {
            throw new BillingException('FEATURE_DISABLED', '撮合制未开通', 403, ['feature' => 'marketplace']);
        }
    }

    /** 按 billing 单号或市场单号找订单（只认市场类型） */
    public function find(string $no): ?object
    {
        $o = DB::table('orders')->where('order_no', $no)->first();
        if ($o === null) {
            $o = DB::table('orders')->where('ref_type', self::REF_TYPE)->where('ref_id', $no)->whereIn('type', self::TYPES)->orderByDesc('id')->first();
        }

        return $o !== null && self::isMarketType($o->type) ? $o : null;
    }

    public function findOrFail(string $no): object
    {
        return $this->find($no) ?? throw BillingException::notFound('订单不存在');
    }

    // ---------------- 建单 ----------------

    /**
     * @param  array<string, mixed>  $in  company_id, type, market_order_no, amount_cents, lines[], title?, user_id?, expires_in_minutes?, auto_renew?, invoice?
     * @return object 订单行（重放时带 _duplicate）
     */
    public function create(array $in): object
    {
        $type = strtoupper((string) ($in['type'] ?? 'MARKET'));
        if (! self::isMarketType($type)) {
            throw BillingException::invalid('INVALID_TYPE', '订单类型只能是 '.implode(' / ', self::TYPES));
        }
        $cid = (int) ($in['company_id'] ?? 0);
        $amount = (int) ($in['amount_cents'] ?? 0);
        $mno = trim((string) ($in['market_order_no'] ?? ''));
        if ($cid <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '缺少企业号');
        }
        if ($mno === '') {
            throw BillingException::invalid('MISSING_MARKET_ORDER_NO', '缺少市场订单号');
        }
        if ($amount <= 0) {
            // 0 元订单不建 billing 订单（M1 §3.4、契约 §4.3）
            throw BillingException::invalid('ZERO_AMOUNT', '0 元订单不需要建 billing 订单');
        }
        $idem = 'mkt:'.$mno;
        $existing = DB::table('orders')->where('ext_idem_key', $idem)->first();
        if ($existing !== null) {
            return $this->replay($existing, $cid, $type, $amount);
        }
        $lines = $this->normalizeLines((array) ($in['lines'] ?? []), $amount);
        $hasMarketplace = in_array('MARKETPLACE', array_column($lines, 'settle_mode'), true);
        if ($hasMarketplace) {
            self::assertMarketplace();
        }

        $orderNo = Ids::make('OD');
        $ttl = (int) ($in['expires_in_minutes'] ?? config('billing.market.order_ttl_minutes'));
        $title = trim((string) ($in['title'] ?? ''));
        $invoice = (array) ($in['invoice'] ?? []);
        try {
            DB::transaction(function () use ($orderNo, $cid, $type, $title, $amount, $lines, $ttl, $idem, $mno, $in, $invoice): void {
                DB::table('orders')->insert([
                    'order_no' => $orderNo,
                    'company_id' => $cid,
                    'type' => $type,
                    'sub_type' => isset($in['sub_type']) ? mb_substr(strtoupper((string) $in['sub_type']), 0, 16) : null,
                    'title' => $title !== '' ? mb_substr($title, 0, 128) : null,
                    'qty' => 1,
                    'months' => 0,
                    'list_cents' => array_sum(array_column($lines, 'list_cents')) ?: $amount,
                    'credit_cents' => 0,
                    'payable_cents' => $amount,
                    'status' => 'PENDING',
                    'breakdown' => json_encode([
                        'market_order_no' => $mno,
                        'auto_renew' => (bool) ($in['auto_renew'] ?? false),
                        'has_marketplace' => in_array('MARKETPLACE', array_column($lines, 'settle_mode'), true),
                    ], JSON_UNESCAPED_UNICODE),
                    'expires_at' => now()->addMinutes(max(5, $ttl)),
                    'ext_service' => 'market-service',
                    'ext_idem_key' => $idem,
                    'ref_type' => self::REF_TYPE,
                    'ref_id' => mb_substr($mno, 0, 64),
                    // 原有字段 order_lines 只放简表（企业端「订单与账单」直接列），完整行在 market_order_lines
                    'order_lines' => json_encode(array_map(static fn ($l) => [
                        'line_no' => $l['line_no'], 'label' => $l['title'], 'amount_cents' => $l['alloc_cents'], 'credit_to' => 'REVENUE',
                    ], $lines), JSON_UNESCAPED_UNICODE),
                    'invoice_title' => isset($invoice['title']) ? mb_substr((string) $invoice['title'], 0, 128) : null,
                    'invoice_tax_no' => isset($invoice['tax_no']) ? mb_substr((string) $invoice['tax_no'], 0, 64) : null,
                    'operator_id' => (int) ($in['user_id'] ?? 0),
                    'created_by' => (int) ($in['user_id'] ?? 0),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach ($lines as $l) {
                    DB::table('market_order_lines')->insert($l + [
                        'order_no' => $orderNo, 'company_id' => $cid, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            });
        } catch (QueryException $e) {
            // 并发的同键请求先建好了（ext_idem_key 唯一）
            $again = DB::table('orders')->where('ext_idem_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return $this->replay($again, $cid, $type, $amount);
        }

        return DB::table('orders')->where('order_no', $orderNo)->first();
    }

    private function replay(object $o, int $cid, string $type, int $amount): object
    {
        if ((int) $o->company_id !== $cid || $o->type !== $type || (int) $o->payable_cents !== $amount) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个市场订单号已经建过另一张单', ['order_no' => $o->order_no]);
        }
        $o->_duplicate = true;

        return $o;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function normalizeLines(array $lines, int $amount): array
    {
        if ($lines === [] || count($lines) > 200) {
            throw BillingException::invalid('INVALID_LINES', '订单行要有 1–200 行');
        }
        $out = [];
        $seen = [];
        $sum = 0;
        foreach (array_values($lines) as $i => $l) {
            $no = (int) ($l['line_no'] ?? ($i + 1));
            if ($no <= 0 || isset($seen[$no])) {
                throw BillingException::invalid('INVALID_LINES', '行号要是正整数且不能重复', ['line_no' => $no]);
            }
            $seen[$no] = true;
            $alloc = (int) ($l['alloc_cents'] ?? $l['amount_cents'] ?? -1);
            if ($alloc < 0) {
                throw BillingException::invalid('INVALID_LINES', '第 '.$no.' 行缺少分摊额 alloc_cents');
            }
            $mode = strtoupper((string) ($l['settle_mode'] ?? 'RESALE'));
            if (! in_array($mode, ['RESALE', 'MARKETPLACE'], true)) {
                throw BillingException::invalid('INVALID_LINES', 'settle_mode 只能是 RESALE / MARKETPLACE', ['line_no' => $no]);
            }
            // 主体一律用 *_type 显式区分平台 / 伙伴，不用 id 魔数（伙伴主体 id 从 1 自增）
            $sellerType = self::partyType($l['seller_type'] ?? null, $mode === 'MARKETPLACE' ? 'PARTNER' : 'PLATFORM');
            $issuerType = self::partyType($l['invoice_issuer_type'] ?? null, $mode === 'MARKETPLACE' ? 'PARTNER' : 'PLATFORM');
            $seller = $sellerType === 'PARTNER' ? (int) ($l['seller_partner_id'] ?? 0) : null;
            $issuer = $issuerType === 'PARTNER' ? (int) ($l['invoice_issuer_id'] ?? 0) : null;
            $payee = mb_substr((string) ($l['payee_id'] ?? 'PLATFORM'), 0, 32);
            if ($mode === 'RESALE' && ($sellerType !== 'PLATFORM' || $issuerType !== 'PLATFORM')) {
                // 经销制：平台是卖方、开票方（MZ6），值固定
                throw BillingException::invalid('INVALID_LINES', '经销制订单行的卖方、开票方只能是平台', ['line_no' => $no]);
            }
            if (($sellerType === 'PARTNER' && $seller <= 0) || ($issuerType === 'PARTNER' && $issuer <= 0)) {
                throw BillingException::invalid('INVALID_LINES', '卖方 / 开票方是伙伴时要给伙伴主体 id', ['line_no' => $no]);
            }
            $bearer = isset($l['discount_bearer']) && $l['discount_bearer'] !== '' ? strtoupper((string) $l['discount_bearer']) : null;
            if ($bearer !== null && ! in_array($bearer, ['PLATFORM', 'PARTNER'], true)) {
                throw BillingException::invalid('INVALID_LINES', 'discount_bearer 只能是 PLATFORM / PARTNER', ['line_no' => $no]);
            }
            // owner_type 显式给；没给时：带了 owner_partner_id（> 0）= 伙伴，否则自营
            $ownerType = self::partyType($l['owner_type'] ?? null, (int) ($l['owner_partner_id'] ?? 0) > 0 ? 'PARTNER' : 'PLATFORM');
            $owner = $ownerType === 'PARTNER' ? (int) ($l['owner_partner_id'] ?? 0) : null;
            if ($ownerType === 'PARTNER' && $owner <= 0) {
                throw BillingException::invalid('INVALID_LINES', 'owner_type = PARTNER 时要给 owner_partner_id', ['line_no' => $no]);
            }
            $discount = max(0, (int) ($l['discount_cents'] ?? 0));
            $subsidy = max(0, (int) ($l['subsidy_cents'] ?? 0));
            $bp = isset($l['commission_bp']) ? (int) $l['commission_bp'] : null;
            if ($bp !== null && ($bp < 0 || $bp > 10000)) {
                throw BillingException::invalid('INVALID_LINES', 'commission_bp 要在 0–10000', ['line_no' => $no]);
            }
            // 结算基数：market 给了就用；没给时伙伴行 = 分摊实付 + 平台承担的折扣 + 平台补贴，自营行 0
            $basis = array_key_exists('settle_basis_cents', $l) ? max(0, (int) $l['settle_basis_cents'])
                : ($ownerType === 'PLATFORM' ? 0 : $alloc + ($bearer === 'PLATFORM' ? $discount : 0) + $subsidy);
            $out[] = [
                'line_no' => $no,
                'product_id' => (int) ($l['product_id'] ?? 0),
                'product_code' => isset($l['product_code']) ? mb_substr((string) $l['product_code'], 0, 64) : null,
                'sku_id' => isset($l['sku_id']) ? (int) $l['sku_id'] : null,
                'title' => mb_substr((string) ($l['title'] ?? $l['label'] ?? ''), 0, 128),
                'qty' => max(1, (int) ($l['qty'] ?? 1)),
                'list_cents' => max(0, (int) ($l['list_cents'] ?? $alloc)),
                'alloc_cents' => $alloc,
                'owned_deduct_cents' => max(0, (int) ($l['owned_deduct_cents'] ?? 0)),
                'discount_cents' => $discount,
                'discount_bearer' => $bearer,
                'subsidy_cents' => $subsidy,
                'tax_code' => isset($l['tax_code']) ? mb_substr((string) $l['tax_code'], 0, 32) : null,
                'invoice_group' => isset($l['invoice_group']) ? mb_substr((string) $l['invoice_group'], 0, 16) : null,
                'pricing_snapshot_id' => isset($l['pricing_snapshot_id']) ? mb_substr((string) $l['pricing_snapshot_id'], 0, 64) : null,
                'owner_type' => $ownerType,
                'owner_partner_id' => $owner,
                'partner_company_id' => isset($l['partner_company_id']) ? (int) $l['partner_company_id'] : null,
                'settle_mode' => $mode,
                'seller_type' => $sellerType,
                'seller_partner_id' => $seller,
                'payee_id' => $payee,
                'invoice_issuer_type' => $issuerType,
                'invoice_issuer_id' => $issuer,
                'bundle_group' => isset($l['bundle_group']) ? mb_substr((string) $l['bundle_group'], 0, 32) : null,
                'bundle_id' => isset($l['bundle_id']) ? (int) $l['bundle_id'] : null,
                'fulfill_type' => isset($l['fulfill_type']) ? mb_substr(strtoupper((string) $l['fulfill_type']), 0, 16) : null,
                'depends_on_line_no' => isset($l['depends_on_line_no']) ? (int) $l['depends_on_line_no'] : null,
                'commission_bp' => $bp,
                'settle_basis_cents' => $basis,
                'extra' => isset($l['extra']) && is_array($l['extra']) ? json_encode($l['extra'], JSON_UNESCAPED_UNICODE) : null,
            ] + \App\Billing\Commission\DistributionService::lineFields($l, $ownerType, $owner, $no); // 官网 Q4：分销人 / 比例快照、商品种类
            $sum += $alloc;
        }
        if ($sum !== $amount) {
            throw BillingException::invalid('LINES_MISMATCH', '各行分摊合计和订单金额对不上', ['lines_cents' => $sum, 'amount_cents' => $amount]);
        }
        usort($out, static fn ($a, $b) => $a['line_no'] <=> $b['line_no']);

        return $out;
    }

    private static function partyType(mixed $v, string $default): string
    {
        $t = strtoupper(trim((string) $v));
        if ($t === '') {
            return $default;
        }
        if (! in_array($t, ['PLATFORM', 'PARTNER'], true)) {
            throw BillingException::invalid('INVALID_LINES', '主体类型只能是 PLATFORM / PARTNER');
        }

        return $t;
    }

    /** @return list<object> */
    public function lines(string $orderNo): array
    {
        return DB::table('market_order_lines')->where('order_no', $orderNo)->orderBy('line_no')->get()->all();
    }

    // ---------------- 付款 ----------------

    /**
     * 付一张市场订单（OrderService::pay 转过来；订单行已锁、状态已校验为 PENDING 且未超时）。
     * $cashOnly：自动续费 / 对公转账入账后的自动付款只扣现金，不动赠送金。
     */
    public function payLocked(object $order, bool $useGift, ?string $sourceCode, int $userId, bool $cashOnly = false): object
    {
        $cid = (int) $order->company_id;
        $amount = (int) $order->payable_cents;
        $lines = $this->lines($order->order_no);
        foreach ($lines as $l) {
            if ($l->settle_mode === 'MARKETPLACE') {
                // 撮合商品不能用钱包余额支付（M2 §5.6；05 §2.4），持牌通道未接，一期无法付款
                throw BillingException::conflict('MARKETPLACE_BALANCE_FORBIDDEN', '撮合制商品不能用余额或预存款支付', ['order_no' => $order->order_no]);
            }
        }
        $paid = ['gift' => 0, 'cash' => 0, 'typed' => 0, 'code' => null];
        if ($sourceCode !== null) {
            if ($cashOnly) {
                throw BillingException::invalid('INVALID_PAY_SOURCE', '自动扣款只能用现金余额');
            }
            $r = $this->partnerOrders->payFromTyped($cid, $sourceCode, (string) $order->type, $amount, $useGift, 'MARKET_PAY', $order->order_no, 'market-pay:'.$order->order_no, $userId);
            $paid['typed'] = $r['typed'];
            $paid['code'] = strtoupper($sourceCode);
        } else {
            $this->wallets->lock($cid);
            $gift = 0;
            if ($useGift && ! $cashOnly) {
                $this->wallets->expireGifts($cid);
                $w = $this->wallets->lockedQuery($cid)->first();
                $gift = min((int) $w->gift_cents, $amount);
            }
            $w = $this->wallets->lockedQuery($cid)->first();
            $cash = $amount - $gift;
            if ($cash > (int) $w->cash_cents) {
                throw BillingException::insufficientBalance($amount, (int) $w->cash_cents + $gift);
            }
            $this->wallets->post($cid, 'MARKET_PAY', $order->order_no, 'market-pay:'.$order->order_no, [
                [Accounts::GIFT, 'D', $gift],
                [Accounts::CASH, 'D', $cash],
                [Accounts::REVENUE, 'C', $amount],
            ], '应用市场 '.$order->order_no, $userId);
            $paid['gift'] = $gift;
            $paid['cash'] = $cash;
        }
        $this->allocate($lines, $paid);

        DB::table('orders')->where('id', $order->id)->update([
            'status' => 'PAID',
            'paid_gift_cents' => $paid['gift'],
            'paid_cash_cents' => $paid['cash'],
            'paid_typed_cents' => $paid['typed'],
            'paid_wallet_code' => $paid['code'],
            'paid_at' => now(),
            'fulfilled_at' => now(),
            'updated_at' => now(),
        ]);
        $fresh = DB::table('orders')->where('id', $order->id)->first();
        $this->notify($fresh, 'PAID');
        // 服务商体系 V2 · N2：按行记推广佣金计提来源（自营 = 官方应用，伙伴行 = 平台佣金部分；只写库、不抛异常）
        app(\App\Billing\Commission\CommissionService::class)->capture($fresh->order_no);

        return $fresh;
    }

    /**
     * 把实付按各行分摊额比例拆成三份记在行上：先拆现金（最大余数法），再拆钱包，剩下的是赠送金；尾差归最后一行。
     *
     * @param  list<object>  $lines
     * @param  array{gift:int, cash:int, typed:int}  $paid
     */
    private function allocate(array $lines, array $paid): void
    {
        $weights = array_map(static fn ($l) => (int) $l->alloc_cents, $lines);
        $cash = self::split($paid['cash'], $weights);
        $typed = self::split($paid['typed'], $weights);
        foreach ($lines as $i => $l) {
            $gift = (int) $l->alloc_cents - $cash[$i] - $typed[$i];
            DB::table('market_order_lines')->where('id', $l->id)->update([
                'paid_cash_cents' => $cash[$i], 'paid_typed_cents' => $typed[$i], 'paid_gift_cents' => $gift, 'updated_at' => now(),
            ]);
        }
    }

    /**
     * 按权重拆整数（每份 ≤ 自己的权重，合计 = total），尾差归最后一个非零权重。total ≤ Σ权重。
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function split(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $out = array_fill(0, count($weights), 0);
        if ($total <= 0 || $sum <= 0) {
            return $out;
        }
        $left = $total;
        $last = null;
        foreach ($weights as $i => $w) {
            if ($w > 0) {
                $last = $i;
            }
        }
        foreach ($weights as $i => $w) {
            if ($i === $last) {
                break;
            }
            $part = min($w, intdiv($total * $w, $sum));
            $out[$i] = $part;
            $left -= $part;
        }
        $out[$last] = $left;
        // 最后一行装不下（理论上不会，total ≤ Σ权重）时往前挪
        if ($out[$last] > $weights[$last]) {
            $over = $out[$last] - $weights[$last];
            $out[$last] = $weights[$last];
            foreach ($weights as $i => $w) {
                if ($over <= 0) {
                    break;
                }
                $room = $w - $out[$i];
                $take = min($room, $over);
                $out[$i] += $take;
                $over -= $take;
            }
        }

        return $out;
    }

    /**
     * 订阅自动续费代扣（MH5）：market 在到期前 3 天对已开自动续费的企业建 MARKET_RENEW 单（auto_renew=true）后调。
     * 只从现金余额扣；不够返回 402 并给企业发提醒（market 侧也会通知）。已付的单重复调返回 PAID。
     */
    public function autoPay(string $no, int $operator = 0): object
    {
        $o = $this->findOrFail($no);
        if ($o->type !== 'MARKET_RENEW') {
            throw BillingException::conflict('STATE_CONFLICT', '只有市场续费单能自动扣款', ['state' => $o->type, 'allowed' => ['MARKET_RENEW']]);
        }
        $b = json_decode((string) $o->breakdown, true) ?: [];
        if (empty($b['auto_renew'])) {
            throw BillingException::conflict('AUTO_RENEW_NOT_ENABLED', '这张续费单没有开自动续费');
        }
        try {
            $order = DB::transaction(function () use ($o, $operator) {
                $x = DB::table('orders')->where('id', $o->id)->lockForUpdate()->first();
                if ($x->status === 'PAID') {
                    return $x;
                }
                $this->assertPayable($x);

                return $this->payLocked($x, false, null, $operator, true);
            });
        } catch (BillingException $e) {
            if ($e->errorCode === 'INSUFFICIENT_BALANCE') {
                $this->alerts->raise((int) $o->company_id, 'WARN', 'MARKET_AUTO_RENEW_FAILED', '应用自动续费扣款失败：余额不足',
                    '请充值后在「我的应用」里手动续费。', ['order_no' => $o->order_no, 'need_cents' => (int) $o->payable_cents], 'market-auto-renew:'.$o->order_no);
            }
            throw $e;
        }
        $this->outbox->flush($order->order_no);

        return $order;
    }

    public function assertPayable(object $o): void
    {
        if ($o->status !== 'PENDING') {
            throw BillingException::conflict('ORDER_NOT_PAYABLE', '订单已关闭或已取消', ['status' => $o->status]);
        }
        if ($o->expires_at !== null && Carbon::parse($o->expires_at)->lt(now())) {
            throw BillingException::conflict('ORDER_EXPIRED', '订单已超时，请重新下单');
        }
    }

    /**
     * 内部关单：PENDING → CLOSED。买家取消 / 平台关闭不带 $onlyExpired，照关；
     * 超时关单（market 的定时任务、billing:pay-timeout）带 $onlyExpired：锁住订单行后再判一次「真的到期、回单也不在审」，
     * 没到期回 409 ORDER_NOT_EXPIRED。这样刚选了对公转账、刚交了回单或刚到账的订单，不会被同时跑的关单任务关掉。
     */
    public function close(string $no, bool $onlyExpired = false): object
    {
        $o = $this->findOrFail($no);
        $order = DB::transaction(function () use ($o, $onlyExpired) {
            $x = DB::table('orders')->where('id', $o->id)->lockForUpdate()->first();
            if (in_array($x->status, ['CLOSED', 'CANCELLED'], true)) {
                return $x;
            }
            if ($onlyExpired && $x->status === 'PENDING' && ! $this->timedOut($x)) {
                throw BillingException::conflict('ORDER_NOT_EXPIRED', '订单还没到付款期限，或转账回单正在审核，不能按超时关闭', [
                    'state' => $x->status, 'expires_at' => $x->expires_at ? Carbon::parse($x->expires_at)->toIso8601String() : null,
                ]);
            }
            if ($x->status !== 'PENDING') {
                throw BillingException::conflict('STATE_CONFLICT', '只有待支付的订单能关闭', ['state' => $x->status, 'allowed' => ['PENDING']]);
            }
            DB::table('orders')->where('id', $x->id)->update(['status' => 'CLOSED', 'cancelled_at' => now(), 'updated_at' => now()]);
            $x = DB::table('orders')->where('id', $x->id)->first();
            $this->notify($x, 'CLOSED');

            return $x;
        });
        $this->outbox->flush($order->order_no);

        return $order;
    }

    /** 到期且没有在审的回单（调用方已锁订单行；这里再锁充值单，和上传回单互斥） */
    private function timedOut(object $o): bool
    {
        if ($o->expires_at === null || Carbon::parse($o->expires_at)->gt(now())) {
            return false;
        }

        return empty($o->pay_recharge_no)
            || DB::table('recharges')->where('recharge_no', $o->pay_recharge_no)->lockForUpdate()->value('status') !== 'SUBMITTED';
    }

    /** billing:pay-timeout 用：逐张关到期的市场订单，返回关了几张 */
    public function closeExpired(int $limit = 1000): int
    {
        $n = 0;
        $nos = DB::table('orders')->where('status', 'PENDING')->where('expires_at', '<', now())->whereIn('type', self::TYPES)->orderBy('id')->limit($limit)->pluck('order_no');
        foreach ($nos as $no) {
            try {
                if ($this->close((string) $no, true)->status === 'CLOSED') {
                    $n++;
                }
            } catch (BillingException) {
                // 回单在审 / 刚付掉 / 刚延期：不关
            } catch (Throwable $e) {
                Log::warning('billing.market.close_expired_failed', ['order_no' => $no, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /**
     * 开票申请（MH9）：订单完成后由 market 代买家申请。
     * H5（2026-12-20）起接上开票流程：先照旧记抬头和 REQUESTED，再尝试生成一张开票申请（平台审核台可见）；
     * 平台开票没开 / 开票主体没配 / 这张单没有可开金额时不报错，只在 $this->lastInvoiceResult 里写原因，订单仍是 REQUESTED（线下处理）。
     */
    public function requestInvoice(string $no, array $in): object
    {
        $o = $this->findOrFail($no);
        if ($o->status !== 'PAID') {
            throw BillingException::conflict('STATE_CONFLICT', '只有已支付的订单能申请开票', ['state' => $o->status, 'allowed' => ['PAID']]);
        }
        $this->lastInvoiceResult = null;
        if (in_array($o->invoice_status, ['REQUESTED', 'ISSUED'], true)) {
            return $o;
        }
        DB::table('orders')->where('id', $o->id)->update([
            'invoice_status' => 'REQUESTED',
            'invoice_title' => isset($in['title']) ? mb_substr((string) $in['title'], 0, 128) : $o->invoice_title,
            'invoice_tax_no' => isset($in['tax_no']) ? mb_substr((string) $in['tax_no'], 0, 64) : $o->invoice_tax_no,
            'updated_at' => now(),
        ]);
        $o = DB::table('orders')->where('id', $o->id)->first();
        try {
            $app = app(\App\Billing\Invoice\InvoiceService::class)->applyForMarketOrder($o, $in);
            $this->lastInvoiceResult = ['application_no' => $app['application_no'], 'status' => $app['status'], 'amount_cents' => $app['amount_cents']];
        } catch (BillingException $e) {
            $this->lastInvoiceResult = ['application_no' => null, 'code' => $e->errorCode, 'message' => $e->getMessage()];
        }

        return DB::table('orders')->where('id', $o->id)->first();
    }

    /** 最近一次 requestInvoice 生成开票申请的结果（给 MarketInternalController 回给 market） @var array<string, mixed>|null */
    public ?array $lastInvoiceResult = null;

    // ---------------- 对公转账（M1 §3.4：转账审核期订单保留 7 天） ----------------

    /**
     * 企业选对公转账付这张市场订单：生成一张金额 = 订单应付的对公转账充值单，关联到订单；订单有效期延到 transfer_ttl_days。
     * 企业照常上传回单，平台审核入账后（FinanceService）自动用现金付这张单。重复调用返回同一张充值单。
     *
     * @return array<string, mixed> 充值单（含收款账户）
     */
    public function startTransfer(int $companyId, string $orderNo, int $userId, FinanceService $finance): array
    {
        // 全程锁订单行：和超时关单、余额付款、重复点击互斥（不锁的话，单子可能刚被关掉又生成了一张没人认的转账单）
        $no = DB::transaction(function () use ($companyId, $orderNo, $userId, $finance): string {
            $o = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($o === null || ! self::isMarketType($o->type)) {
                throw BillingException::notFound('订单不存在');
            }
            if (! empty($o->pay_recharge_no) && $o->status === 'PENDING'
                && in_array(DB::table('recharges')->where('recharge_no', $o->pay_recharge_no)->value('status'), self::TRANSFER_OPEN, true)) {
                return (string) $o->pay_recharge_no;
            }
            $this->assertPayable($o);
            foreach ($this->lines($o->order_no) as $l) {
                if ($l->settle_mode === 'MARKETPLACE') {
                    throw BillingException::conflict('MARKETPLACE_BALANCE_FORBIDDEN', '撮合制商品不能走对公转账充值支付', ['order_no' => $o->order_no]);
                }
            }
            $rc = (string) $finance->createRecharge($companyId, (int) $o->payable_cents, 'BANK_TRANSFER', $userId)['recharge_no'];
            DB::table('recharges')->where('recharge_no', $rc)->update(['for_order_no' => $o->order_no, 'updated_at' => now()]);
            DB::table('orders')->where('id', $o->id)->update([
                'pay_recharge_no' => $rc,
                'expires_at' => now()->addDays((int) config('billing.transfer_ttl_days')),
                'updated_at' => now(),
            ]);

            return $rc;
        });
        $this->transferChanged($no);

        return $finance->presentRecharge(DB::table('recharges')->where('recharge_no', $no)->first());
    }

    /** 转账单有变化（生成 / 交回单 / 驳回）：通知 market 来反查，更新它那边的付款期限和状态。发不出去也没关系，market 每分钟会自己查 */
    public function transferChanged(string $rechargeNo): void
    {
        try {
            $r = DB::table('recharges')->where('recharge_no', $rechargeNo)->first();
            $o = $r !== null && ! empty($r->for_order_no) ? DB::table('orders')->where('order_no', $r->for_order_no)->where('status', 'PENDING')->first() : null;
            if ($o === null) {
                return;
            }
            $this->notify($o, 'TRANSFER', ['event_key' => $o->order_no.':TRANSFER:'.$r->recharge_no.':'.$r->status.':'.Carbon::parse($r->updated_at)->timestamp]);
            $this->outbox->flush($o->order_no);
        } catch (Throwable $e) {
            Log::warning('billing.market.transfer_notify_failed', ['recharge_no' => $rechargeNo, 'error' => $e->getMessage()]);
        }
    }

    /** 充值入账后：这笔转账是为某张市场订单付的，就用现金自动付掉（失败只告警，钱留在余额里，企业可以再手动付） */
    public function afterRechargePaid(string $rechargeNo): void
    {
        $r = DB::table('recharges')->where('recharge_no', $rechargeNo)->first();
        if ($r === null || empty($r->for_order_no) || $r->status !== 'PAID') {
            return;
        }
        try {
            $order = DB::transaction(function () use ($r) {
                $o = DB::table('orders')->where('order_no', $r->for_order_no)->lockForUpdate()->first();
                if ($o === null || $o->status !== 'PENDING') {
                    $this->lateTransfer($r, $o);

                    return null;
                }
                // 不看有效期：回单在审期间订单不会被关（billing:pay-timeout 跳过），钱到了就付

                return $this->payLocked($o, false, null, (int) ($r->created_by ?? 0), true);
            });
            if ($order !== null) {
                $this->outbox->flush($order->order_no);
            }
        } catch (Throwable $e) {
            // 留至少 1 天给企业手动付（钱已经在余额里，别因为期限到了又被关掉）
            DB::table('orders')->where('order_no', $r->for_order_no)->where('status', 'PENDING')->where('expires_at', '<', now()->addDay())
                ->update(['expires_at' => now()->addDay(), 'updated_at' => now()]);
            Log::warning('billing.market.transfer_autopay_failed', ['recharge_no' => $rechargeNo, 'error' => $e->getMessage()]);
            $this->alerts->raise((int) $r->company_id, 'WARN', 'MARKET_TRANSFER_AUTOPAY_FAILED', '转账已入账，但市场订单没能自动付款',
                '款项已在企业余额里，请到「订单与账单」手动支付。', ['recharge_no' => $rechargeNo, 'order_no' => $r->for_order_no], 'market-transfer-autopay:'.$rechargeNo);
        }
    }

    /**
     * 转账入账时订单已经不是待支付：钱留在企业余额，给企业和平台各留一条提醒（同一张转账单只提醒一次）。
     * 订单正是这笔钱付掉的（重复审核会再走到这里）就什么都不做：自动付款一定不早于入账时间。
     */
    private function lateTransfer(object $r, ?object $o): void
    {
        $paidOtherWay = $o !== null && $o->status === 'PAID';
        if ($paidOtherWay && $r->reviewed_at !== null && Carbon::parse($o->paid_at)->gte(Carbon::parse($r->reviewed_at))) {
            return;
        }
        $title = $paidOtherWay ? '转账已入账，这张订单之前已经用余额付过' : '转账已入账，但应用市场订单已经关闭';
        $body = '款项 '.number_format((int) $r->amount_cents / 100, 2).' 元已进入企业余额，没有丢失。'
            .($paidOtherWay ? '可以留着下次用，或申请退款。' : '请重新下单，用余额付款；不想买了可以申请退款。');
        $data = ['recharge_no' => $r->recharge_no, 'order_no' => $r->for_order_no, 'market_order_no' => $o->ref_id ?? null, 'amount_cents' => (int) $r->amount_cents];
        $this->alerts->raise((int) $r->company_id, 'WARN', 'MARKET_TRANSFER_LATE', $title, $body, $data, 'market-transfer-late:'.$r->recharge_no);
        $this->alerts->raise(null, 'WARN', 'MARKET_TRANSFER_LATE', $title, '企业 '.$r->company_id.' 的转账单 '.$r->recharge_no.' 入账时订单 '.$r->for_order_no.' 已不是待支付，款项在企业余额里，请联系企业确认。',
            $data, 'market-transfer-late:'.$r->recharge_no.':platform');
    }

    // ---------------- 回调 ----------------

    /** 订单状态变了：排一条回调 market（调用方在事务里） */
    public function notify(object $order, string $status, array $extra = []): void
    {
        if (! self::isMarketType($order->type)) {
            return;
        }
        $payload = array_merge([
            'event_key' => $order->order_no.':'.$status,
            'order_no' => $order->order_no,
            'market_order_no' => $order->ref_id,
            'type' => $order->type,
            'status' => $status,
            'company_id' => (int) $order->company_id,
            'amount_cents' => (int) $order->payable_cents,
            'paid_cents' => (int) $order->paid_gift_cents + (int) $order->paid_cash_cents + (int) ($order->paid_typed_cents ?? 0),
            'paid' => ['cash_cents' => (int) $order->paid_cash_cents, 'gift_cents' => (int) $order->paid_gift_cents,
                'typed_cents' => (int) ($order->paid_typed_cents ?? 0), 'wallet_code' => $order->paid_wallet_code ?? null],
            'paid_at' => $order->paid_at ? Carbon::parse($order->paid_at)->toIso8601String() : null,
            'occurred_at' => now()->toIso8601String(),
        ], $extra);
        $this->outbox->enqueue(MarketOutbox::MARKET_CALLBACK, $order->order_no, $payload);
    }

    // ---------------- 展示 ----------------

    /** @return array<string, mixed> 订单展示的补充字段（presentOrder 里合并，只加字段） */
    public function extra(object $o): array
    {
        $lines = $this->lines($o->order_no);
        $refunded = (int) DB::table('market_refunds')->where('order_no', $o->order_no)->where('status', 'REFUNDED')->sum('amount_cents');
        $pendingRefund = (int) DB::table('market_refunds')->where('order_no', $o->order_no)->where('status', 'PENDING')->sum('amount_cents');
        $mno = (string) $o->ref_id;

        return [
            'category' => 'MARKET',
            'sub_type' => $o->sub_type ?? null,
            'market_order_no' => $mno,
            'ref_type' => $o->ref_type,
            'ref_id' => $o->ref_id,
            'paid_typed_cents' => (int) ($o->paid_typed_cents ?? 0),
            'paid_wallet_code' => $o->paid_wallet_code ?? null,
            'due_cents' => $o->status === 'PENDING' ? (int) $o->payable_cents : 0,
            'payable_now' => $o->status === 'PENDING',
            'cancellable' => $o->status === 'PENDING',
            'refunded_cents' => $refunded,
            'refund_pending_cents' => $pendingRefund,
            'pay_recharge_no' => $o->pay_recharge_no ?? null,
            // 选了对公转账、转账单还没作废：market 据此把付款期限跟着 expires_at 走
            'transfer_open' => ! empty($o->pay_recharge_no) && DB::table('recharges')->where('recharge_no', $o->pay_recharge_no)->whereIn('status', self::TRANSFER_OPEN)->exists(),
            'transfer_reviewing' => ! empty($o->pay_recharge_no) && DB::table('recharges')->where('recharge_no', $o->pay_recharge_no)->where('status', 'SUBMITTED')->exists(),
            'has_marketplace' => collect($lines)->contains(fn ($l) => $l->settle_mode === 'MARKETPLACE'),
            // 企业端「订单与账单」点进去跳市场订单详情（MH11）
            'market_path' => '/app-market/orders?no='.rawurlencode($mno),
            'market_lines' => array_map(fn ($l) => $this->presentLine($l), $lines),
        ];
    }

    /** @return array<string, mixed> */
    public function presentLine(object $l): array
    {
        return [
            'line_no' => (int) $l->line_no, 'product_id' => (int) $l->product_id, 'product_code' => $l->product_code, 'sku_id' => $l->sku_id !== null ? (int) $l->sku_id : null,
            'title' => $l->title, 'qty' => (int) $l->qty, 'list_cents' => (int) $l->list_cents, 'alloc_cents' => (int) $l->alloc_cents,
            'owned_deduct_cents' => (int) $l->owned_deduct_cents, 'discount_cents' => (int) $l->discount_cents, 'discount_bearer' => $l->discount_bearer,
            'subsidy_cents' => (int) $l->subsidy_cents, 'tax_code' => $l->tax_code, 'invoice_group' => $l->invoice_group, 'pricing_snapshot_id' => $l->pricing_snapshot_id,
            'owner_type' => $l->owner_type, 'owner_partner_id' => $l->owner_partner_id !== null ? (int) $l->owner_partner_id : null,
            'settle_mode' => $l->settle_mode, 'seller_type' => $l->seller_type, 'seller_partner_id' => $l->seller_partner_id !== null ? (int) $l->seller_partner_id : null,
            'payee_id' => $l->payee_id, 'invoice_issuer_type' => $l->invoice_issuer_type, 'invoice_issuer_id' => $l->invoice_issuer_id !== null ? (int) $l->invoice_issuer_id : null, 'bundle_group' => $l->bundle_group,
            'bundle_id' => $l->bundle_id !== null ? (int) $l->bundle_id : null, 'fulfill_type' => $l->fulfill_type,
            'depends_on_line_no' => $l->depends_on_line_no !== null ? (int) $l->depends_on_line_no : null,
            'commission_bp' => $l->commission_bp !== null ? (int) $l->commission_bp : null, 'settle_basis_cents' => (int) $l->settle_basis_cents,
            'paid' => ['cash_cents' => (int) $l->paid_cash_cents, 'gift_cents' => (int) $l->paid_gift_cents, 'typed_cents' => (int) $l->paid_typed_cents],
            'refunded' => ['cash_cents' => (int) $l->refunded_cash_cents, 'gift_cents' => (int) $l->refunded_gift_cents, 'typed_cents' => (int) $l->refunded_typed_cents],
            'refunded_cents' => (int) $l->refunded_cash_cents + (int) $l->refunded_gift_cents + (int) $l->refunded_typed_cents,
        ];
    }

    /** @return list<array{label:string, amount_cents:int, note?:string|null}> 企业端明细行 */
    public function displayLines(object $o): array
    {
        $out = [];
        foreach ($this->lines($o->order_no) as $l) {
            $note = (int) $l->owned_deduct_cents > 0 ? '已拥有抵扣 '.number_format((int) $l->owned_deduct_cents / 100, 2).' 元' : null;
            $out[] = ['label' => $l->title !== '' ? $l->title : '第 '.$l->line_no.' 行', 'amount_cents' => (int) $l->alloc_cents, 'note' => $note];
        }
        $refunded = (int) DB::table('market_refunds')->where('order_no', $o->order_no)->where('status', 'REFUNDED')->sum('amount_cents');
        if ($refunded > 0) {
            $out[] = ['label' => '已退款', 'amount_cents' => -$refunded, 'note' => '按原支付方式退回'];
        }
        $out[] = ['label' => '应付', 'amount_cents' => (int) $o->payable_cents];

        return $out;
    }

    public function title(object $o): string
    {
        return ! empty($o->title) ? (string) $o->title : (self::TITLES[$o->type] ?? $o->type);
    }
}
