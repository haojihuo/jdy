<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\EntitlementService;
use App\Billing\OrderService;
use App\Billing\Partner\GiftService;
use App\Billing\Partner\GrantService;
use App\Billing\Partner\PartnerOrderService;
use App\Billing\Partner\PenaltyService;
use App\Billing\Partner\SandboxService;
use App\Billing\Partner\TypedWalletService;
use App\Billing\Support\Accounts;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\Support\ProvisionPendingException;
use App\Billing\Upstream\UpstreamSync;
use App\Billing\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 合作伙伴体系的 billing 内部接口（product/13 §5 H1–H10），只给 partner-service 等内部服务调（X-Billing-Internal-Token）。
 * 企业号一律取请求体的 company_id（没有时取 X-Company-Id）；操作人取 operator_id（没有时取 X-User-Id）。
 */
class PartnerInternalController extends Controller
{
    public function __construct(
        private readonly PartnerOrderService $partnerOrders,
        private readonly OrderService $orders,
        private readonly PenaltyService $penalties,
        private readonly TypedWalletService $typed,
        private readonly GrantService $grants,
        private readonly GiftService $gifts,
        private readonly SandboxService $sandbox,
        private readonly EntitlementService $entitlements,
        private readonly WalletService $wallets,
        private readonly UpstreamSync $sync,
        private readonly AuditLogger $audit,
    ) {}

    private function cid(Request $r, ?int $given = null): int
    {
        $cid = $given ?? (int) $r->input('company_id', 0);
        if ($cid <= 0) {
            $cid = (int) $r->attributes->get('company_id', 0);
        }
        if ($cid <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '缺少 company_id');
        }

        return $cid;
    }

    private function operator(Request $r): int
    {
        return (int) ($r->input('operator_id') ?: $r->attributes->get('user_id', 0));
    }

    private function service(Request $r): string
    {
        return (string) $r->attributes->get('service', '');
    }

    /** @return array<string, mixed> */
    private function presentOrder(object $o): array
    {
        return $this->orders->presentOrder($o, true) + [
            'company_id' => (int) $o->company_id,
            'idempotency_key' => $o->ext_idem_key ?? null,
            'duplicate' => ! empty($o->_duplicate),
            // 企业端收银台：费用中心「订单与账单」里按单号打开
            'pay_path' => '/plan-center?tab=orders&order_no='.$o->order_no,
        ];
    }

    // ---------------- H1 订单 ----------------

    public function createOrder(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'sometimes|integer|min:1',
            'type' => 'required|in:PARTNER_FEE,PENALTY,WALLET_TOPUP',
            'sub_type' => 'sometimes|nullable|string|max:16',
            'title' => 'sometimes|nullable|string|max:128',
            'amount_cents' => 'required|integer|min:1|max:100000000000',
            'months' => 'sometimes|nullable|integer|min:0|max:120',
            'idempotency_key' => 'required|string|max:128',
            'ref_type' => 'sometimes|nullable|string|max:48',
            'ref_id' => 'sometimes|nullable|string|max:64',
            'target_wallet_type' => 'sometimes|nullable|string|max:32',
            'lines' => 'sometimes|array|max:20',
            'lines.*.item' => 'sometimes|nullable|string|max:32',
            'lines.*.label' => 'sometimes|nullable|string|max:64',
            'lines.*.amount_cents' => 'required_with:lines|integer|min:1',
            'lines.*.credit_to' => 'sometimes|nullable|string|max:32',
            'expires_in_minutes' => 'sometimes|nullable|integer|min:5|max:525600',
            // PENALTY 用
            'reason' => 'required_if:type,PENALTY|nullable|string|max:255',
            'operator_id' => 'sometimes|nullable|integer|min:0',
            'approver_id' => 'sometimes|nullable|integer|min:0',
            'appeal_days' => 'sometimes|nullable|integer|min:0|max:90',
            'deduct_order' => 'sometimes|nullable|array|max:3',
            'deduct_order.*' => 'string|max:32',
        ]);
        $in['company_id'] = $this->cid($request);
        $in['operator_id'] = $this->operator($request);
        $o = $in['type'] === 'PENALTY'
            ? $this->penalties->create($in, $this->service($request))
            : $this->partnerOrders->create($in, $this->service($request));
        if (empty($o->_duplicate)) {
            $this->audit->log($request, 'internal.order.create', 'order', $o->order_no, null, ['type' => $o->type, 'amount_cents' => (int) $o->payable_cents, 'service' => $this->service($request), 'approver_id' => $in['approver_id'] ?? null], $in['operator_id'], (int) $o->company_id);
        }

        return Api::ok($this->presentOrder($o));
    }

    public function showOrder(string $no): JsonResponse
    {
        $o = DB::table('orders')->where('order_no', $no)->first();
        if ($o === null) {
            throw BillingException::notFound('订单不存在');
        }

        return Api::ok($this->presentOrder($o));
    }

    /**
     * 按调用方的幂等键反查伙伴订单，只查不建（建单应答丢了、对方没有单号时用）。
     * 没有时回 200 + found=false：不能用 404 表示，旧版本没有这条路由时也是 404，对方会误以为「确实没有这张单」。
     */
    public function findOrder(Request $request): JsonResponse
    {
        $in = $request->validate(['idempotency_key' => 'required|string|max:128']);
        $o = DB::table('orders')->where('ext_idem_key', $in['idempotency_key'])->whereIn('type', PartnerOrderService::TYPES)->first();

        return Api::ok(['found' => $o !== null, 'order' => $o === null ? null : $this->presentOrder($o)]);
    }

    public function closeOrder(Request $request, string $no): JsonResponse
    {
        $request->validate(['reason' => 'sometimes|nullable|string|max:255']);
        $o = $this->partnerOrders->close($no, (string) $request->input('reason', ''));
        $this->audit->log($request, 'internal.order.close', 'order', $no, null, ['status' => $o->status, 'reason' => $request->input('reason')], $this->operator($request), (int) $o->company_id);

        return Api::ok($this->presentOrder($o));
    }

    /**
     * 代扣（A 包自动续费）：{sources: ['TYPED:PREPAID','MAIN_CASH'], use_gift: false}，按顺序试，
     * 第一个能整单付清的来源付；全都不够时返回最后一个来源的错误（通常 402 INSUFFICIENT_BALANCE）。
     * 也认单个 source。来源名：MAIN_CASH / MAIN / BALANCE = 企业余额，TYPED:{code} = 类型化钱包。
     */
    public function payOrder(Request $request, string $no): JsonResponse
    {
        $in = $request->validate([
            'sources' => 'sometimes|array|max:5',
            'sources.*' => ['string', 'max:40', 'regex:/^(MAIN|MAIN_CASH|BALANCE|CASH|TYPED:[A-Za-z0-9_]{1,32})$/i'],
            'source' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^(MAIN|MAIN_CASH|BALANCE|CASH|TYPED:[A-Za-z0-9_]{1,32})$/i'],
            'use_gift' => 'sometimes|boolean',
        ]);
        $o = DB::table('orders')->where('order_no', $no)->first();
        if ($o === null) {
            throw BillingException::notFound('订单不存在');
        }
        $cid = (int) $o->company_id;
        $sources = array_values((array) ($in['sources'] ?? [])) ?: [($in['source'] ?? 'MAIN')];
        $last = null;
        foreach ($sources as $src) {
            $src = strtoupper((string) $src);
            $source = str_starts_with($src, 'TYPED:') ? $src : null;
            try {
                $order = $this->orders->pay($cid, $no, (bool) ($in['use_gift'] ?? false), $this->operator($request), $source);
                $this->audit->log($request, 'internal.order.pay', 'order', $no, null, ['source' => $src, 'paid_cents' => $order['paid_cents'] ?? null, 'service' => $this->service($request)], $this->operator($request), $cid);
                if (($order['category'] ?? null) !== 'PARTNER') {
                    $this->sync->syncCompany($cid);
                }

                return Api::ok($order + ['paid_source' => $src]);
            } catch (BillingException $e) {
                // 这个来源付不了（余额不够 / 钱包规则不允许）就试下一个；其他错误（订单状态等）直接抛
                if (! in_array($e->errorCode, ['INSUFFICIENT_BALANCE', 'WALLET_RULE_VIOLATION', 'UNKNOWN_WALLET_TYPE'], true)) {
                    throw $e;
                }
                $last = $e;
            }
        }
        throw $last;
    }

    /** 已付伙伴订单退款：{amount_cents, to:'CASH', idempotency_key, reason}。规则见 PartnerOrderService::refund */
    public function refundOrder(Request $request, string $no): JsonResponse
    {
        $in = $request->validate([
            'amount_cents' => 'required|integer|min:1|max:100000000000',
            'to' => 'sometimes|nullable|string|max:16',
            'idempotency_key' => 'required|string|max:128',
            'reason' => 'required|string|max:255',
        ]);
        $r = $this->partnerOrders->refund($no, (int) $in['amount_cents'], $in['idempotency_key'], $in['reason'], $this->operator($request));
        if (! $r['duplicate']) {
            $this->audit->log($request, 'internal.order.refund', 'order', $no, null, $r, $this->operator($request), (int) $r['company_id']);
        }

        return Api::ok($r);
    }

    // ---------------- H4 违约账单 ----------------

    public function createPenalty(Request $request): JsonResponse
    {
        $request->merge(['type' => 'PENALTY']);

        return $this->createOrder($request);
    }

    public function executePenalty(Request $request, string $no): JsonResponse
    {
        $op = $this->operator($request);
        $o = $this->penalties->execute($no, $op);
        $this->audit->log($request, 'internal.penalty.execute', 'order', $no, null, ['status' => $o->status, 'service' => $this->service($request)], $op, (int) $o->company_id);

        return Api::ok($this->presentOrder($o));
    }

    public function cancelPenalty(Request $request, string $no): JsonResponse
    {
        $in = $request->validate(['reason' => 'required|string|max:255']);
        $op = $this->operator($request);
        $o = $this->penalties->cancel($no, $op, $in['reason']);
        $this->audit->log($request, 'internal.penalty.cancel', 'order', $no, null, ['status' => $o->status, 'reason' => $in['reason']], $op, (int) $o->company_id);

        return Api::ok($this->presentOrder($o));
    }

    /**
     * 执行后退回（X1 R2 P2-9）：投诉处罚被撤销 / 申诉成立时原路退回。双人：operator_id（发起）≠ approver_id（复核），
     * 两个 id 都由 partner 从网关拿的真实操作人填（partner 侧还校验两人都在审核岗）；只有 partner 专用口令能调。
     */
    public function reversePenalty(Request $request, string $no): JsonResponse
    {
        $in = $request->validate([
            'reason' => 'required|string|max:255', 'idempotency_key' => 'required|string|max:128',
            'operator_id' => 'required|integer|min:1', 'approver_id' => 'required|integer|min:1',
        ]);
        $o = $this->penalties->reverse($no, $in['idempotency_key'], (int) $in['operator_id'], (int) $in['approver_id'], $in['reason']);
        $p = DB::table('penalties')->where('order_no', $no)->first();
        $this->audit->log($request, 'internal.penalty.reverse', 'order', $no, null, [
            'status' => $o->status, 'penalty_status' => $p->status ?? null, 'reason' => $in['reason'], 'approver_id' => (int) $in['approver_id'],
            'caller' => $request->attributes->get('caller'), 'service' => $this->service($request),
        ], (int) $in['operator_id'], (int) $o->company_id);

        return Api::ok($this->presentOrder($o));
    }

    // ---------------- H3 类型化钱包 ----------------

    public function typedWallets(int $companyId): JsonResponse
    {
        return Api::ok(['company_id' => $companyId, 'items' => $this->typed->listForCompany($companyId)]);
    }

    public function typedWalletOp(Request $request, string $op): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'sometimes|integer|min:1',
            'wallet_code' => 'required|string|max:32',
            'amount_cents' => 'required|integer|min:1|max:100000000000',
            'idempotency_key' => 'required|string|max:128',
            'operator_id' => 'required|integer|min:1',
            'approver_id' => 'sometimes|nullable|integer|min:0',
            'reason' => 'required|string|max:255',
            'from' => 'sometimes|nullable|in:FROZEN,AVAILABLE',
            // X1：EXIT = 伙伴身份全部退出后的保证金退回（跳过 EXCESS_ONLY、强制双人），见 TypedWalletService::op
            'reason_code' => 'sometimes|nullable|in:EXIT',
            'ref_type' => 'sometimes|nullable|string|max:48',
            'ref_id' => 'sometimes|nullable|string|max:64',
        ]);
        $in['company_id'] = $this->cid($request);
        $r = $this->typed->op($op, $in, $this->service($request));
        if (! $r['duplicate']) {
            $this->audit->log($request, 'internal.typed_wallet.'.$op, 'typed_wallet', $in['company_id'].':'.$r['wallet_code'], null, $r + ['caller' => $this->service($request), 'reason_code' => $in['reason_code'] ?? null], (int) $in['operator_id'], $in['company_id']);
        }

        return Api::ok($r);
    }

    public function typedWalletRequirement(Request $request, int $companyId, string $code): JsonResponse
    {
        $in = $request->validate(['required_cents' => 'required|integer|min:0', 'revision' => 'sometimes|integer|min:0']);

        return Api::ok($this->typed->setRequired($companyId, $code, (int) $in['required_cents'], (int) ($in['revision'] ?? 0)));
    }

    // ---------------- H5 权益加成 ----------------

    public function putGrants(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'sometimes|integer|min:1',
            'source' => 'required|string|max:32',
            'source_ref' => 'required|string|max:64',
            'items' => 'present|array',
            'items.*.value' => 'required',
            'items.*.mode' => 'sometimes|nullable|string|max:16',
            'valid_until' => 'sometimes|nullable|date',
        ]);
        $cid = $this->cid($request);
        $rows = $this->grants->put($cid, $in['source'], $in['source_ref'], (array) $in['items'], $in['valid_until'] ?? null, $this->operator($request));
        $this->audit->log($request, 'internal.grants.put', 'company', $cid, null, ['source' => $in['source'], 'source_ref' => $in['source_ref'], 'items' => $rows], $this->operator($request), $cid);

        return Api::ok(['company_id' => $cid, 'source' => strtoupper($in['source']), 'source_ref' => $in['source_ref'], 'items' => $rows]);
    }

    public function deleteGrants(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'required|integer|min:1',
            'source' => 'required|string|max:32',
            'source_ref' => 'required|string|max:64',
        ]);
        $n = $this->grants->delete((int) $in['company_id'], $in['source'], $in['source_ref']);
        $this->audit->log($request, 'internal.grants.delete', 'company', $in['company_id'], null, $in + ['deleted' => $n], $this->operator($request), (int) $in['company_id']);

        return Api::ok(['deleted' => $n]);
    }

    public function listGrants(Request $request): JsonResponse
    {
        $in = $request->validate(['company_id' => 'required|integer|min:1', 'source' => 'sometimes|nullable|string|max:32', 'source_ref' => 'sometimes|nullable|string|max:64']);

        return Api::ok(['items' => $this->grants->list((int) $in['company_id'], $in['source'] ?? null, $in['source_ref'] ?? null)]);
    }

    // ---------------- H6 礼包与套餐券 ----------------

    public function gifts(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'sometimes|integer|min:1',
            'idempotency_key' => 'required|string|max:128',
            'source_ref' => 'sometimes|nullable|string|max:64',
            'items' => 'required|array|min:1|max:20',
            'items.*.type' => 'required|string|max:24',
        ]);
        $in['company_id'] = $this->cid($request);
        $in['items'] = $request->input('items');
        $in['operator_id'] = $this->operator($request);
        $r = $this->gifts->grant($in);
        if ($r['subscription_changed']) {
            $this->sync->syncCompany($in['company_id']);
        }
        if (! $r['duplicate']) {
            $this->audit->log($request, 'internal.gifts.grant', 'company', $in['company_id'], null, $r, $in['operator_id'], $in['company_id']);
        }

        return Api::ok($r);
    }

    public function revokeGift(Request $request, string $key): JsonResponse
    {
        $r = $this->gifts->revoke($key, $this->operator($request));
        $this->audit->log($request, 'internal.gifts.revoke', 'gift', $key, null, $r, $this->operator($request));

        return Api::ok($r);
    }

    public function coupons(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'sometimes|integer|min:1',
            'edition_code' => 'required|string|max:32',
            'months' => 'required|integer|min:1|max:36',
            'source_ref' => 'sometimes|nullable|string|max:64',
            'idempotency_key' => 'sometimes|nullable|string|max:128',
            'validity_days' => 'sometimes|nullable|integer|min:1|max:3650',
        ]);
        $cid = $this->cid($request);

        return Api::ok($this->gifts->issueCoupon($cid, $in['edition_code'], (int) $in['months'], $in['source_ref'] ?? null, $in['idempotency_key'] ?? null, (int) ($in['validity_days'] ?? 365)));
    }

    public function revokeCoupon(Request $request, int $id): JsonResponse
    {
        $r = $this->gifts->revokeCoupon($id);
        $this->audit->log($request, 'internal.coupon.revoke', 'coupon', $id, null, $r, $this->operator($request), (int) $r['company_id']);

        return Api::ok($r);
    }

    // ---------------- H8 沙箱 ----------------

    public function putSandbox(Request $request): JsonResponse
    {
        $in = $request->validate([
            'sandbox_company_id' => 'required|integer|min:1',
            'origin_company_id' => 'required|integer|min:1',
            'payer_company_id' => 'required|integer|min:1',
            'delegation_id' => 'sometimes|nullable|string|max:64',
        ]);
        $r = $this->sandbox->put($in, $this->operator($request));
        $this->audit->log($request, 'internal.sandbox.put', 'company', $in['sandbox_company_id'], null, $r, $this->operator($request), (int) $in['sandbox_company_id']);

        return Api::ok($r);
    }

    public function deleteSandbox(Request $request, int $id): JsonResponse
    {
        $r = $this->sandbox->delete($id);
        $this->audit->log($request, 'internal.sandbox.delete', 'company', $id, null, $r, $this->operator($request), $id);

        return Api::ok($r);
    }

    // ---------------- H10 汇总 ----------------

    public function summary(int $id): JsonResponse
    {
        $edition = null;
        $rank = 0;
        try {
            $ctx = $this->entitlements->context($id);
            $edition = $ctx['exempt_reason'] === 'PLATFORM' || $ctx['exempt_reason'] === 'BRIDGE' ? $ctx['exempt_reason'] : ($ctx['sub']->edition_code ?? null);
            $rank = (int) ($ctx['edition']->rank ?? 0);
        } catch (ProvisionPendingException) {
            // 上游问不到：版本留空
        }
        $paidQ = DB::table('orders')->where('company_id', $id)->whereIn('status', ['PAID', 'REFUNDED'])->whereNotIn('type', ['WALLET_TOPUP', 'PENALTY']);
        $refunded = (int) (clone $paidQ)->sum('refunded_cents'); // S13-5：退掉的不算消费
        $w = $this->wallets->get($id);
        $arrears = (int) DB::table('penalties')->where('company_id', $id)->where('status', 'EXECUTED')->sum(DB::raw('arrears_cents - arrears_paid_cents'));
        $first = (clone $paidQ)->min('paid_at');
        // X1（R2 P1-10）：对公转账回单已传、财务还在审（recharges.status = SUBMITTED）——伙伴缴费节点据此不按超时关单
        $inReview = DB::table('recharges')->where('company_id', $id)->where('status', 'SUBMITTED');

        return Api::ok([
            'company_id' => $id,
            'edition' => $edition,
            'edition_rank' => $rank,
            'paid_months' => (int) (clone $paidQ)->where('status', 'PAID')->whereIn('type', ['NEW', 'RENEW', 'DOWNGRADE'])->sum('months'),
            'total_paid_cents' => (int) (clone $paidQ)->sum(DB::raw('paid_gift_cents + paid_cash_cents + paid_typed_cents')) - $refunded,
            'total_cash_paid_cents' => (int) (clone $paidQ)->sum('paid_cash_cents') - $refunded,
            'cash_cents' => (int) $w->cash_cents,
            'gift_cents' => (int) $w->gift_cents,
            'arrears_cents' => max(0, $arrears),
            'first_paid_at' => $first ? Carbon::parse($first)->toIso8601String() : null,
            'recharges_in_review' => (int) (clone $inReview)->count(),
            'recharges_in_review_cents' => (int) (clone $inReview)->sum('amount_cents'),
        ]);
    }

    public function receivables(int $id): JsonResponse
    {
        $w = $this->wallets->get($id);
        $pending = DB::table('orders')->where('company_id', $id)->where('status', 'PENDING')->whereIn('type', PartnerOrderService::TYPES)
            ->orderBy('id')->get()->map(fn ($o) => [
                'order_no' => $o->order_no, 'type' => $o->type, 'status' => $o->status, 'title' => $this->partnerOrders->title($o),
                'amount_cents' => (int) $o->payable_cents,
                'due_cents' => max(0, (int) $o->payable_cents - (int) $o->paid_gift_cents - (int) $o->paid_cash_cents - (int) $o->paid_typed_cents),
                'ref_type' => $o->ref_type, 'ref_id' => $o->ref_id,
                'created_at' => Carbon::parse($o->created_at)->toIso8601String(),
            ])->all();
        $penalties = DB::table('penalties')->where('company_id', $id)->whereIn('status', ['FROZEN', 'EXECUTED'])->orderBy('id')->get()
            ->map(fn ($p) => ['order_no' => $p->order_no, 'type' => 'PENALTY'] + PenaltyService::presentPenalty($p))->all();
        $arrears = 0;
        $inAppeal = 0;
        foreach ($penalties as $p) {
            $p['status'] === 'FROZEN' ? $inAppeal += $p['amount_cents'] : $arrears += $p['arrears_cents'];
        }
        $overage = intdiv((int) $w->overage_pending_micros + Accounts::MICROS_PER_CENT - 1, Accounts::MICROS_PER_CENT);

        return Api::ok([
            'company_id' => $id,
            'pending_orders' => $pending,
            // 平铺清单（A 包按 type 挑）：待付伙伴订单 + 违约账单（违约单带 penalty 块；due_cents 为还要缴的）
            'items' => array_values(array_merge(
                array_values(array_filter($pending, fn ($o) => $o['type'] !== 'PENALTY')),
                array_map(fn ($p) => [
                    'order_no' => $p['order_no'], 'type' => 'PENALTY', 'status' => $p['status'], 'title' => '违约账单',
                    'amount_cents' => $p['amount_cents'], 'due_cents' => $p['status'] === 'FROZEN' ? $p['amount_cents'] : $p['arrears_cents'], 'penalty' => $p,
                ], $penalties),
            )),
            'penalties' => $penalties,
            'arrears_cents' => $arrears,
            'penalties_in_appeal_cents' => $inAppeal,
            'pending_overage_cents' => $overage,
            'typed_wallets' => $this->typed->listForCompany($id),
            // 退出前还欠平台的（按最坏情况：申诉中的违约金也算）
            'total_due_cents' => $arrears + $inAppeal + $overage,
        ]);
    }
}
