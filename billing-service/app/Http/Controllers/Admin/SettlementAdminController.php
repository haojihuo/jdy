<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Market\DebtService;
use App\Billing\Market\MarketRefundService;
use App\Billing\Market\SettlementService;
use App\Billing\Market\StatementService;
use App\Billing\Reconciler;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 平台端「伙伴结算」与「市场退款审批」（product/15 MH3、MH6；页面 platform-manage_billing-settlements 归 MF2）。
 * /api/v1/billing/admin/settlements*、/api/v1/billing/admin/market-refunds*，必须平台管理员。
 * 钱相关一律双人：付款、扣保证金、调账 / 异议改判、确认收到应付平台款走 settlement_ops（发起 → 另一人审批）；
 * 市场退款审批人 ≠ 发起人。所有写操作写 audit_logs。
 */
class SettlementAdminController extends Controller
{
    public function __construct(
        private readonly SettlementService $items,
        private readonly StatementService $statements,
        private readonly DebtService $debts,
        private readonly MarketRefundService $refunds,
        private readonly AuditLogger $audit,
    ) {}

    private function op(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }

    private function statement(int $id): object
    {
        return DB::table('partner_statements')->where('id', $id)->first() ?? throw BillingException::notFound('结算单不存在');
    }

    // ---------------- 查询 ----------------

    public function index(Request $request): JsonResponse
    {
        $in = $request->validate([
            'status' => 'sometimes|nullable|string|max:24', 'partner_subject_id' => 'sometimes|nullable|integer|min:1',
            'statement_kind' => 'sometimes|nullable|string|max:24', 'cycle_code' => 'sometimes|nullable|string|max:40',
            'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = DB::table('partner_statements');
        foreach (['status', 'partner_subject_id', 'statement_kind', 'cycle_code'] as $f) {
            if (! empty($in[$f])) {
                $q->where($f, $in[$f]);
            }
        }
        $size = (int) ($in['page_size'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($s) => $this->statements->present($s))->all(),
            'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function show(int $id): JsonResponse
    {
        return Api::ok($this->statements->present($this->statement($id), true));
    }

    public function itemList(Request $request): JsonResponse
    {
        $in = $request->validate([
            'status' => 'sometimes|nullable|string|max:16', 'partner_subject_id' => 'sometimes|nullable|integer|min:1',
            'order_no' => 'sometimes|nullable|string|max:64', 'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = DB::table('partner_settlement_items');
        if (! empty($in['status'])) {
            $q->where('status', $in['status']);
        }
        if (! empty($in['partner_subject_id'])) {
            $q->where('partner_subject_id', (int) $in['partner_subject_id']);
        }
        if (! empty($in['order_no'])) {
            $q->where(fn ($w) => $w->where('order_no', $in['order_no'])->orWhere('market_order_no', $in['order_no']));
        }
        $size = (int) ($in['page_size'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($i) => $this->items->presentItem($i))->all(),
            'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function debtList(Request $request): JsonResponse
    {
        $in = $request->validate(['stage' => 'sometimes|nullable|string|max:24', 'partner_subject_id' => 'sometimes|nullable|integer|min:1']);
        $q = DB::table('partner_debts');
        if (! empty($in['stage'])) {
            $q->where('stage', $in['stage']);
        }
        if (! empty($in['partner_subject_id'])) {
            $q->where('partner_subject_id', (int) $in['partner_subject_id']);
        }

        return Api::ok(['items' => $q->orderByDesc('id')->limit(500)->get()->map(fn ($d) => DebtService::present($d))->all()]);
    }

    public function ops(Request $request): JsonResponse
    {
        $in = $request->validate(['status' => 'sometimes|nullable|string|max:16', 'kind' => 'sometimes|nullable|string|max:24']);
        $q = DB::table('settlement_ops');
        if (! empty($in['status'])) {
            $q->where('status', $in['status']);
        }
        if (! empty($in['kind'])) {
            $q->where('kind', $in['kind']);
        }

        return Api::ok(['items' => $q->orderByDesc('id')->limit(500)->get()->map(fn ($o) => StatementService::presentOp($o))->all()]);
    }

    public function summary(int $subjectId): JsonResponse
    {
        return Api::ok($this->items->summary($subjectId));
    }

    /** 对账恒等式（M2 §5.7）只跑结算部分，不冻结企业 */
    public function reconcile(Reconciler $reconciler): JsonResponse
    {
        $issues = $reconciler->checkSettlement();

        return Api::ok(['ok' => $issues === [], 'issues' => $issues]);
    }

    // ---------------- 出单（生成复核） ----------------

    public function generate(Request $request): JsonResponse
    {
        $in = $request->validate([
            'date' => 'sometimes|nullable|date', 'partner_subject_id' => 'sometimes|nullable|integer|min:1',
            'force' => 'sometimes|boolean', 'dry_run' => 'sometimes|boolean',
        ]);
        $r = $this->statements->generateAll(isset($in['date']) ? Carbon::parse($in['date']) : null,
            isset($in['partner_subject_id']) ? (int) $in['partner_subject_id'] : null, (bool) ($in['force'] ?? false), (bool) ($in['dry_run'] ?? true));
        if (! $r['dry_run']) {
            $this->audit->log($request, 'settlement.generate', 'statement', null, $in, $r);
        }

        return Api::ok($r);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $st = $this->statements->review($id, $this->op($request));
        $this->audit->log($request, 'settlement.review', 'statement', $st->statement_no, null, ['reviewed_by' => $this->op($request)]);

        return Api::ok($this->statements->present($st));
    }

    public function verifyInvoice(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['approve' => 'required|boolean', 'note' => 'sometimes|nullable|string|max:255']);
        $st = $this->statements->verifyInvoice($id, (bool) $in['approve'], $this->op($request), $in['note'] ?? null);
        $this->audit->log($request, 'settlement.verify_invoice', 'statement', $st->statement_no, null, $in);

        return Api::ok($this->statements->present($st));
    }

    public function payRequest(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['note' => 'sometimes|nullable|string|max:255']);
        $op = $this->statements->requestPay($id, $this->op($request), $in['note'] ?? null);
        $this->audit->log($request, 'settlement.pay_request', 'statement', $this->statement($id)->statement_no, null, $op);

        return Api::ok($op);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $st = $this->statements->close($id);
        $this->audit->log($request, 'settlement.close', 'statement', $st->statement_no, null, ['status' => $st->status]);

        return Api::ok($this->statements->present($st));
    }

    public function receivableReceived(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['amount_cents' => 'required|integer|min:1', 'bank_serial_no' => 'required|string|max:64', 'note' => 'sometimes|nullable|string|max:255']);
        $op = $this->statements->requestReceivableReceived($id, (int) $in['amount_cents'], $in['bank_serial_no'], $this->op($request), $in['note'] ?? null);
        $this->audit->log($request, 'settlement.receivable_received', 'statement', $this->statement($id)->statement_no, null, $op);

        return Api::ok($op);
    }

    // ---------------- 调账 / 异议裁定 ----------------

    public function resolveDispute(Request $request, int $itemId): JsonResponse
    {
        $in = $request->validate([
            'outcome' => 'required|string|in:KEEP,VOID,ADJUST,keep,void,adjust', 'amount_cents' => 'sometimes|nullable|integer',
            'reason' => 'required|string|max:255',
        ]);
        if (strtoupper($in['outcome']) === 'KEEP') {
            $it = $this->statements->keepDisputed($itemId);
            $this->audit->log($request, 'settlement.dispute.keep', 'settlement_item', $it->item_no, null, $in);

            return Api::ok($this->items->presentItem($it));
        }
        $op = $this->statements->requestAdjust(0, $itemId, $in['outcome'], (int) ($in['amount_cents'] ?? 0), $in['reason'], $this->op($request));
        $this->audit->log($request, 'settlement.dispute.adjust_request', 'settlement_item', (string) $itemId, null, $op);

        return Api::ok($op);
    }

    public function adjust(Request $request): JsonResponse
    {
        $in = $request->validate(['partner_subject_id' => 'required|integer|min:1', 'amount_cents' => 'required|integer|between:-10000000000,10000000000', 'reason' => 'required|string|max:255']);
        $op = $this->statements->requestAdjust((int) $in['partner_subject_id'], null, 'ADJUST', (int) $in['amount_cents'], $in['reason'], $this->op($request));
        $this->audit->log($request, 'settlement.adjust_request', 'partner', (string) $in['partner_subject_id'], null, $op);

        return Api::ok($op);
    }

    // ---------------- 欠款 ----------------

    public function deductDeposit(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['note' => 'sometimes|nullable|string|max:255']);
        $op = $this->debts->requestDeposit($id, $this->op($request), $in['note'] ?? null, $this->statements);
        $this->audit->log($request, 'settlement.debt.deposit_request', 'debt', (string) $id, null, $op);

        return Api::ok($op);
    }

    public function issueReceivable(Request $request, int $id): JsonResponse
    {
        $st = $this->debts->issueReceivable($id, $this->op($request));
        $this->audit->log($request, 'settlement.debt.receivable', 'debt', (string) $id, null, ['statement_no' => $st->statement_no]);

        return Api::ok($this->statements->present($st));
    }

    /** ⑤ 逾期欠款转违约账单（双人第一步） */
    public function toPenalty(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['note' => 'sometimes|nullable|string|max:255']);
        $op = $this->debts->requestPenalty($id, $this->op($request), $in['note'] ?? null, $this->statements);
        $this->audit->log($request, 'settlement.debt.penalty_request', 'debt', (string) $id, null, $op);

        return Api::ok($op);
    }

    // ---------------- 双人审批 ----------------

    public function approveOp(Request $request, string $opNo): JsonResponse
    {
        $in = $request->validate(['bank_serial_no' => 'sometimes|nullable|string|max:64', 'note' => 'sometimes|nullable|string|max:255']);
        $before = DB::table('settlement_ops')->where('op_no', $opNo)->first();
        $op = $this->statements->approveOp($opNo, $this->op($request), $in);
        $this->audit->log($request, 'settlement.op.approve', 'settlement_op', $opNo, $before, $op);

        return Api::ok($op);
    }

    public function rejectOp(Request $request, string $opNo): JsonResponse
    {
        $in = $request->validate(['note' => 'sometimes|nullable|string|max:255']);
        $op = $this->statements->rejectOp($opNo, $this->op($request), $in['note'] ?? null);
        $this->audit->log($request, 'settlement.op.reject', 'settlement_op', $opNo, null, $op);

        return Api::ok($op);
    }

    // ---------------- 市场退款审批（MH3） ----------------

    public function marketRefunds(Request $request): JsonResponse
    {
        $in = $request->validate(['status' => 'sometimes|nullable|string|max:16', 'company_id' => 'sometimes|nullable|integer|min:1', 'order_no' => 'sometimes|nullable|string|max:64']);
        $q = DB::table('market_refunds');
        if (! empty($in['status'])) {
            $q->where('status', $in['status']);
        }
        if (! empty($in['company_id'])) {
            $q->where('company_id', (int) $in['company_id']);
        }
        if (! empty($in['order_no'])) {
            $q->where(fn ($w) => $w->where('order_no', $in['order_no'])->orWhere('market_order_no', $in['order_no']));
        }

        return Api::ok(['items' => $q->orderByDesc('id')->limit(500)->get()->map(fn ($r) => $this->refunds->present($r, false))->all()]);
    }

    public function approveMarketRefund(Request $request, string $no): JsonResponse
    {
        $in = $request->validate(['note' => 'sometimes|nullable|string|max:255']);
        $r = $this->refunds->review($no, true, $this->op($request), $in['note'] ?? null);
        $this->audit->log($request, 'market.refund.approve', 'market_refund', $no, null, $r);

        return Api::ok($r);
    }

    public function rejectMarketRefund(Request $request, string $no): JsonResponse
    {
        $in = $request->validate(['note' => 'required|string|max:255']);
        $r = $this->refunds->review($no, false, $this->op($request), $in['note']);
        $this->audit->log($request, 'market.refund.reject', 'market_refund', $no, null, $r);

        return Api::ok($r);
    }
}
