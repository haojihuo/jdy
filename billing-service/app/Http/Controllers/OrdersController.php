<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\OrderService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 企业端：报价、下单、余额支付、订单（财务权限，D8） */
class OrdersController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly UpstreamSync $sync,
        private readonly AuditLogger $audit,
    ) {}

    public function quote(Request $request): JsonResponse
    {
        $in = $request->validate([
            'type' => 'required|in:NEW,RENEW,UPGRADE,DOWNGRADE,PACK',
            'sku_code' => 'required|string|max:48',
            'cycle' => 'sometimes|nullable|in:MONTH,YEAR',
            'qty' => 'sometimes|integer|min:1|max:100',
            // 套餐券（product/13 H6）
            'coupon_id' => 'sometimes|nullable|integer|min:1',
        ]);

        return Api::ok($this->orders->quote((int) $request->attributes->get('company_id'), $in, (int) $request->attributes->get('user_id')));
    }

    public function store(Request $request): JsonResponse
    {
        $in = $request->validate([
            'quote_id' => 'required|string|max:40',
            'invoice_title' => 'sometimes|nullable|string|max:128',
            'invoice_tax_no' => 'sometimes|nullable|string|max:64',
        ]);

        return Api::ok($this->orders->createOrder((int) $request->attributes->get('company_id'), $in['quote_id'], (int) $request->attributes->get('user_id'), $in));
    }

    public function pay(Request $request, string $no): JsonResponse
    {
        $in = $request->validate([
            'use_gift' => 'sometimes|boolean',
            // MAIN（默认，企业余额）或 TYPED:{钱包类型}（如 TYPED:PREPAID 预存款）
            'source' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^(MAIN|BALANCE|TYPED:[A-Za-z0-9_]{1,32})$/i'],
        ]);
        $cid = (int) $request->attributes->get('company_id');
        $order = $this->orders->pay($cid, $no, (bool) ($in['use_gift'] ?? true), (int) $request->attributes->get('user_id'), $in['source'] ?? null);
        $this->audit->log($request, 'order.pay', 'order', $no, null, ['payable_cents' => $order['payable_cents'], 'gift' => $order['paid_gift_cents'], 'cash' => $order['paid_cash_cents']]
            + (isset($order['paid_typed_cents']) ? ['typed' => $order['paid_typed_cents'], 'wallet_code' => $order['paid_wallet_code'] ?? null] : []));
        // 履约已经在事务里完成；写回上游在事务外做，失败只记下来由 billing:settle 重试（伙伴类订单不动订阅，不用写回）
        if (! in_array($order['category'] ?? null, ['PARTNER', 'MARKET'], true)) {
            $this->sync->syncCompany($cid);
        }

        return Api::ok($order);
    }

    public function index(Request $request): JsonResponse
    {
        $in = $request->validate([
            'status' => 'sometimes|nullable|in:PENDING,PAID,CANCELLED,CLOSED',
            // 按类型 / 分类筛（合作伙伴体系新增：PARTNER = 伙伴年费、违约账单、钱包充值）
            'type' => 'sometimes|nullable|in:NEW,RENEW,UPGRADE,DOWNGRADE,PACK,PARTNER_FEE,PENALTY,WALLET_TOPUP,MARKET,MARKET_RENEW,MARKET_ADDON,MARKET_PROMO',
            // MARKET = 应用市场订单（product/15 MH11）
            'category' => 'sometimes|nullable|in:PARTNER,PLAN,MARKET',
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
            'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $in['limit'] = $in['page_size'] ?? $in['limit'] ?? 20;
        $q = DB::table('orders')->where('company_id', (int) $request->attributes->get('company_id'));
        if (! empty($in['status'])) {
            $q->where('status', $in['status']);
        }
        if (! empty($in['type'])) {
            $q->where('type', $in['type']);
        }
        if (! empty($in['category'])) {
            $partner = \App\Billing\Partner\PartnerOrderService::TYPES;
            $market = \App\Billing\Market\MarketOrderService::TYPES;
            match ($in['category']) {
                'PARTNER' => $q->whereIn('type', $partner),
                'MARKET' => $q->whereIn('type', $market),
                default => $q->whereNotIn('type', array_merge($partner, $market)),
            };
        }
        $limit = (int) ($in['limit'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $total = (clone $q)->count();
        $items = $q->orderByDesc('id')->forPage($page, $limit)->get()->map(fn ($o) => $this->orders->presentOrder($o, true))->all();

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    public function show(Request $request, string $no): JsonResponse
    {
        $o = DB::table('orders')->where('order_no', $no)->where('company_id', (int) $request->attributes->get('company_id'))->first();
        if ($o === null) {
            throw BillingException::notFound('订单不存在');
        }

        return Api::ok($this->orders->presentOrder($o, true));
    }

    public function cancel(Request $request, string $no): JsonResponse
    {
        return Api::ok($this->orders->cancel((int) $request->attributes->get('company_id'), $no));
    }

    /**
     * 应用市场订单选「对公转账」（M1 §3.4）：生成一张关联这张单的转账充值单（含收款账户），订单保留 7 天；
     * 企业照常在充值记录里上传回单，平台审核入账后自动付这张单。
     */
    public function transfer(Request $request, string $no, \App\Billing\Market\MarketOrderService $market, \App\Billing\FinanceService $finance): JsonResponse
    {
        $cid = (int) $request->attributes->get('company_id');
        $r = $market->startTransfer($cid, $no, (int) $request->attributes->get('user_id'), $finance);
        $this->audit->log($request, 'market.order.transfer', 'order', $no, null, ['recharge_no' => $r['recharge_no'], 'amount_cents' => $r['amount_cents']]);

        return Api::ok($r);
    }
}
