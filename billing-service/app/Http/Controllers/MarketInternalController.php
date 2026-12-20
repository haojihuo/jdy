<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\CompanyRegistry;
use App\Billing\EntitlementService;
use App\Billing\Market\MarketOrderService;
use App\Billing\Market\MarketRefundService;
use App\Billing\Market\SettlementService;
use App\Billing\OrderService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\UsageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 应用市场的 billing 内部接口（product/15 §5.2 MH1–MH6、MH9）。
 * 市场资金接口只认 market-service 的专用口令（billing.caller:market-service）；check-batch 任何内部调用方都能问；
 * receivable-summary 给 market-service 和 partner-service（P1 退出、P6 上架闸门）。
 */
class MarketInternalController extends Controller
{
    public function __construct(
        private readonly MarketOrderService $market,
        private readonly MarketRefundService $refunds,
        private readonly SettlementService $settlement,
        private readonly OrderService $orders,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
        private readonly \App\Billing\Market\DebtService $debts,
    ) {}

    /** @return array<string, mixed> */
    private function presentOrder(object $o): array
    {
        return $this->orders->presentOrder($o, true) + [
            'company_id' => (int) $o->company_id,
            'idempotency_key' => $o->ref_id,
            'duplicate' => ! empty($o->_duplicate),
            // 企业端收银台：费用中心「订单与账单」里按单号打开（前端也可以直接用收银台组件 orderNo 模式）
            'pay_path' => '/plan-center?tab=orders&order_no='.$o->order_no,
        ];
    }

    // ---------------- MH1 订单 ----------------

    public function createOrder(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'required|integer|min:1',
            'type' => 'sometimes|string|in:MARKET,MARKET_RENEW,MARKET_ADDON,MARKET_PROMO',
            'market_order_no' => 'required_without:idempotency_key|nullable|string|max:64',
            'idempotency_key' => 'sometimes|nullable|string|max:64',
            'amount_cents' => 'required|integer|min:0',
            'title' => 'sometimes|nullable|string|max:128',
            'sub_type' => 'sometimes|nullable|string|max:16',
            'user_id' => 'sometimes|nullable|integer|min:0',
            'expires_in_minutes' => 'sometimes|nullable|integer|min:5|max:20160',
            'auto_renew' => 'sometimes|boolean',
            'invoice' => 'sometimes|nullable|array',
            'lines' => 'required|array|min:1|max:200',
            'lines.*.line_no' => 'sometimes|integer|min:1',
            'lines.*.alloc_cents' => 'sometimes|integer|min:0',
        ]);
        // 幂等键 = 市场订单号（契约 §4.3）；只给了 idempotency_key 也认
        // 行字段很多（product/15 §5.2），validate 只校验了骨架，完整行从原始输入取
        $in['lines'] = (array) $request->input('lines');
        $in['market_order_no'] = (string) ($in['market_order_no'] ?? $in['idempotency_key']);
        $in['user_id'] = (int) ($in['user_id'] ?? $request->attributes->get('user_id', 0));
        $o = $this->market->create($in);

        return Api::ok($this->presentOrder($o));
    }

    public function showOrder(string $no): JsonResponse
    {
        return Api::ok($this->presentOrder($this->market->findOrFail($no)));
    }

    /** only_expired = true：超时关单，没到期或回单在审回 409 ORDER_NOT_EXPIRED */
    public function closeOrder(Request $request, string $no): JsonResponse
    {
        return Api::ok($this->presentOrder($this->market->close($no, $request->boolean('only_expired'))));
    }

    /** MH5：自动续费代扣（只扣现金） */
    public function autoPay(Request $request, string $no): JsonResponse
    {
        $o = $this->market->autoPay($no, (int) ($request->input('operator_id') ?: $request->attributes->get('user_id', 0)));
        $this->audit->log($request, 'market.order.auto_pay', 'order', $o->order_no, null, ['amount_cents' => (int) $o->payable_cents], 0, (int) $o->company_id);

        return Api::ok($this->presentOrder($o));
    }

    /** MH9：订单完成后申请开票（一期线下开，只记状态） */
    public function invoiceRequest(Request $request, string $no): JsonResponse
    {
        $in = $request->validate([
            'title' => 'sometimes|nullable|string|max:128', 'tax_no' => 'sometimes|nullable|string|max:64',
            // H5：接上开票流程后可选带收票邮箱、发票类型、申请人
            'email' => 'sometimes|nullable|string|max:120', 'invoice_type' => 'sometimes|nullable|string|in:digital_normal,digital_special',
            'user_id' => 'sometimes|nullable|integer|min:0', 'remark' => 'sometimes|nullable|string|max:200',
        ]);

        return Api::ok($this->presentOrder($this->market->requestInvoice($no, $in)) + ['invoice_application' => $this->market->lastInvoiceResult]);
    }

    // ---------------- MH3 退款 ----------------

    public function refund(Request $request, string $no): JsonResponse
    {
        $in = $request->validate([
            'idempotency_key' => 'required|string|max:128',
            'amount_cents' => 'required_without:lines|nullable|integer|min:1',
            'lines' => 'required_without:amount_cents|nullable|array|max:200',
            'lines.*.line_no' => 'required_with:lines|integer|min:1',
            'lines.*.amount_cents' => 'required_with:lines|integer|min:1',
            'reason' => 'required|string|max:255',
            'reason_kind' => 'sometimes|nullable|string|max:32',
            'after_sale_no' => 'sometimes|nullable|string|max:64',
            'operator_id' => 'sometimes|nullable|integer|min:0',
            'approver_id' => 'sometimes|nullable|integer|min:0',
        ]);
        $in['operator_id'] = (int) ($in['operator_id'] ?? $request->attributes->get('user_id', 0));
        $r = $this->refunds->request($no, $in);
        if (! $r['duplicate']) {
            $this->audit->log($request, 'market.refund.request', 'market_refund', $r['refund_no'], null, $r, $in['operator_id'], $r['company_id']);
        }

        return Api::ok($r);
    }

    public function refundList(string $no): JsonResponse
    {
        $o = $this->market->findOrFail($no);
        $items = DB::table('market_refunds')->where('order_no', $o->order_no)->orderBy('id')->get()->map(fn ($r) => $this->refunds->present($r, false))->all();

        return Api::ok(['items' => $items]);
    }

    // ---------------- MH4 组合预检 ----------------

    /**
     * 一次问多个计量项的合计需求（组合预检，M3 §4.2）。同一计量项的 qty 合计后再问一次；STOCK 的 current 由调用方给（取第一条给的）。
     * 一律 200：{allowed, items:[{meter, qty, allowed, code?, http_status?, message?, data}]}，配额不足项的 data 就是 /check 的 402 data，
     * market 原样嵌进 INSTALL_PRECHECK_FAILED。
     */
    public function checkBatch(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'sometimes|integer|min:1',
            'items' => 'required|array|min:1|max:50',
            'items.*.meter' => 'required_without:items.*.feature|nullable|string|max:48',
            'items.*.feature' => 'required_without:items.*.meter|nullable|string|max:48',
            'items.*.qty' => ['sometimes', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,4})?$/'],
            'items.*.current' => 'sometimes|nullable|integer|min:0',
        ]);
        $cid = (int) ($in['company_id'] ?? $request->attributes->get('company_id', 0));
        if ($cid <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '缺少企业号');
        }
        $agg = [];
        foreach ($in['items'] as $it) {
            $m = (string) (($it['meter'] ?? '') !== '' ? $it['meter'] : $it['feature']);
            $agg[$m] ??= ['qty' => 0, 'current' => null];
            $agg[$m]['qty'] += UsageService::ceilQty($it['qty'] ?? 1);
            if ($agg[$m]['current'] === null && isset($it['current'])) {
                $agg[$m]['current'] = (int) $it['current'];
            }
        }
        $out = [];
        $allowed = true;
        foreach ($agg as $meter => $a) {
            $r = $this->entitlements->check($cid, $meter, $a['qty'], $a['current']);
            $row = ['meter' => $meter, 'qty' => $a['qty'], 'allowed' => (bool) $r['allowed']];
            if (! $r['allowed']) {
                $allowed = false;
                $data = $r;
                unset($data['allowed'], $data['reason_code'], $data['http_status'], $data['message'], $data['exempt'], $data['enforced']);
                $row += ['code' => $r['reason_code'], 'http_status' => $r['http_status'], 'message' => $r['message'], 'data' => $data];
            } else {
                $row['data'] = array_diff_key($r, array_flip(['allowed']));
            }
            $out[] = $row;
        }

        return Api::ok(['company_id' => $cid, 'allowed' => $allowed, 'items' => $out]);
    }

    // ---------------- MH6 结算明细 ----------------

    public function settlementItems(Request $request): JsonResponse
    {
        $in = $request->validate([
            'items' => 'required|array|min:1|max:200',
            'items.*.settle_due_at' => 'required|date',
        ]);

        return Api::ok(['items' => $this->settlement->ingest(array_values((array) $request->input('items')))]);
    }

    public function hold(Request $request): JsonResponse
    {
        $in = $request->validate(['order_no' => 'required|string|max:64', 'line_no' => 'sometimes|nullable|integer|min:1', 'hold_ref' => 'required|string|max:64']);

        return Api::ok(['held' => $this->settlement->hold($in['order_no'], isset($in['line_no']) ? (int) $in['line_no'] : null, $in['hold_ref'])]);
    }

    public function release(Request $request): JsonResponse
    {
        $in = $request->validate(['order_no' => 'required|string|max:64', 'line_no' => 'sometimes|nullable|integer|min:1', 'hold_ref' => 'required|string|max:64']);

        return Api::ok(['released' => $this->settlement->release($in['order_no'], isset($in['line_no']) ? (int) $in['line_no'] : null, $in['hold_ref'])]);
    }

    public function reverse(Request $request): JsonResponse
    {
        if (strtoupper((string) $request->input('recover_mode')) === 'COMPENSATION') {
            return $this->compensationRecover($request);
        }
        $in = $request->validate([
            'order_no' => 'required|string|max:64',
            'line_no' => 'required|integer|min:1',
            'refund_no' => 'sometimes|nullable|string|max:40',
            'basis_cents' => 'required_without:ratio_bp|nullable|integer|min:1',
            'ratio_bp' => 'required_without:basis_cents|nullable|integer|min:1|max:10000',
            'idempotency_key' => 'required|string|max:128',
            'reason' => 'sometimes|nullable|string|max:255',
        ]);
        $r = $this->settlement->reverse($in);
        if (! $r['duplicate']) {
            $this->audit->log($request, 'settlement.reverse', 'order', $in['order_no'], null, $r);
        }

        return Api::ok($r);
    }

    /**
     * K5 先行赔付追偿（14 §0 第 5 点）：market 赔付买家后调用（也可在 reverse 上带 recover_mode=COMPENSATION）。
     * 不冲结算明细（不要再对同一笔赔付调 reverse，否则重复追）；登记一笔 COMPENSATION 欠款，按顺序追：
     * 后两期结算抵减 → 扣保证金（双人）→ 记欠款 / 应付平台款 → 逾期转违约账单（双人）。
     * 伙伴主体可直接给，或给 order_no + line_no 由订单行（owner_type = PARTNER）推出。
     */
    public function compensationRecover(Request $request): JsonResponse
    {
        $in = $request->validate([
            'idempotency_key' => 'required|string|max:100',
            'amount_cents' => 'required|integer|min:1',
            'compensation_no' => 'sometimes|nullable|string|max:64',
            'partner_subject_id' => 'required_without:order_no|nullable|integer|min:1',
            'partner_company_id' => 'sometimes|nullable|integer|min:1',
            'order_no' => 'required_without:partner_subject_id|nullable|string|max:64',
            'line_no' => 'required_with:order_no|nullable|integer|min:1',
            'reason' => 'sometimes|nullable|string|max:200',
        ]);
        if (! empty($in['order_no'])) {
            $o = $this->market->findOrFail($in['order_no']);
            $line = DB::table('market_order_lines')->where('order_no', $o->order_no)->where('line_no', (int) $in['line_no'])->first();
            if ($line === null || $line->owner_type !== 'PARTNER') {
                throw BillingException::invalid('INVALID_LINES', '这一行不是伙伴商品，不能向伙伴追偿');
            }
            if (! empty($in['partner_subject_id']) && (int) $in['partner_subject_id'] !== (int) $line->owner_partner_id) {
                throw BillingException::invalid('LINE_OWNER_MISMATCH', '订单行的主人伙伴和追偿对象不一致');
            }
            $in['partner_subject_id'] = (int) $line->owner_partner_id;
            $in['partner_company_id'] ??= $line->partner_company_id;
            $paid = (int) $line->paid_cash_cents + (int) $line->paid_gift_cents + (int) $line->paid_typed_cents;
            if ((int) $in['amount_cents'] > $paid) {
                // K5：单笔上限 = 订单实付
                throw BillingException::conflict('COMPENSATION_EXCEEDS_PAID', '追偿金额超过这一行的实付', ['paid_cents' => $paid]);
            }
            $in['compensation_no'] ??= $o->ref_id;
        }
        [$d, $dup] = $this->debts->openCompensation($in);
        if (! $dup) {
            $this->audit->log($request, 'settlement.compensation_recover', 'debt', $d->debt_no, null, $in);
        }

        return Api::ok(['mode' => 'COMPENSATION', 'duplicate' => $dup, 'debt' => \App\Billing\Market\DebtService::present($d)]);
    }

    /**
     * 某用户是不是企业财务（与费用中心同一规则，RequireGatewayContext）：超级管理员，或超级管理员指定的财务管理员（且是管理员）。
     * billing 不存角色，role 由 market 按网关头 X-Company-Role 原样传；不传 role 时只按「是否被指定为财务管理员」判断。
     */
    public function financeCheck(Request $request, CompanyRegistry $companies): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'required|integer|min:1', 'user_id' => 'required|integer|min:1',
            'role' => 'sometimes|nullable|string|in:super_admin,admin,member',
        ]);
        $role = $in['role'] ?? null;
        $designated = in_array((int) $in['user_id'], $companies->financeAdmins($companies->settings((int) $in['company_id'])), true);
        $finance = $role === 'super_admin' || ($designated && ($role === null || $role === 'admin'));

        return Api::ok(['company_id' => (int) $in['company_id'], 'user_id' => (int) $in['user_id'], 'finance' => $finance,
            'super_admin' => $role === 'super_admin', 'finance_admin' => $designated, 'role_checked' => $role !== null]);
    }

    public function receivableSummary(int $subjectId): JsonResponse
    {
        return Api::ok($this->settlement->summary($subjectId));
    }
}
