<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\Market\DebtService;
use App\Billing\Market\SellerContextResolver;
use App\Billing\Market\SettlementService;
use App\Billing\Market\StatementService;
use App\Billing\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴端「订单与结算」（product/15 MH6 / MH7；M2 §5.1 第 6–9 步）：/api/v1/billing/partner/*，网关转发、财务权限。
 * 伙伴身份只由 X-Company-Id 经 seller-context 推导（契约 §4.3，不收前端传的伙伴 id）；只能看 / 操作自己主体的单。
 * 用词照 M2 §5.1：待结算货款、结算单、付款记录、应付平台款。
 */
class PartnerSettlementController extends Controller
{
    public function __construct(
        private readonly SellerContextResolver $sellers,
        private readonly SettlementService $items,
        private readonly StatementService $statements,
        private readonly AuditLogger $audit,
    ) {}

    private function subject(Request $r): int
    {
        return $this->sellers->resolve((int) $r->attributes->get('company_id'), (int) $r->attributes->get('user_id'))['subject_id'];
    }

    private function user(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }

    public function summary(Request $request): JsonResponse
    {
        return Api::ok($this->items->summary($this->subject($request)));
    }

    public function statements(Request $request): JsonResponse
    {
        $in = $request->validate(['status' => 'sometimes|nullable|string|max:24', 'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100']);
        $q = DB::table('partner_statements')->where('partner_subject_id', $this->subject($request));
        if (! empty($in['status'])) {
            $q->where('status', $in['status']);
        }
        $size = (int) ($in['page_size'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($s) => $this->statements->present($s))->all(),
            'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $st = DB::table('partner_statements')->where('id', $id)->where('partner_subject_id', $this->subject($request))->first();
        if ($st === null) {
            throw \App\Billing\Support\BillingException::notFound('结算单不存在');
        }

        return Api::ok($this->statements->present($st, true));
    }

    /** 结算明细（待结算货款） */
    public function settlementItems(Request $request): JsonResponse
    {
        $in = $request->validate(['status' => 'sometimes|nullable|string|max:16', 'order_no' => 'sometimes|nullable|string|max:64',
            'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100']);
        $q = DB::table('partner_settlement_items')->where('partner_subject_id', $this->subject($request));
        if (! empty($in['status'])) {
            $q->where('status', $in['status']);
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

    /** 应付平台款（欠款） */
    public function debts(Request $request): JsonResponse
    {
        return Api::ok(['items' => DB::table('partner_debts')->where('partner_subject_id', $this->subject($request))->orderByDesc('id')->limit(200)->get()
            ->map(fn ($d) => DebtService::present($d))->all()]);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $st = $this->statements->confirm($id, $this->subject($request), $this->user($request));
        $this->audit->log($request, 'settlement.confirm', 'statement', $st->statement_no, null, ['status' => $st->status]);

        return Api::ok($this->statements->present($st));
    }

    public function dispute(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['item_ids' => 'required|array|min:1|max:200', 'item_ids.*' => 'integer|min:1', 'reason' => 'required|string|max:255']);
        $st = $this->statements->dispute($id, $this->subject($request), $in['item_ids'], $in['reason'], $this->user($request));
        $this->audit->log($request, 'settlement.dispute', 'statement', $st->statement_no, null, $in);

        return Api::ok($this->statements->present($st, true));
    }

    public function invoice(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'invoice_no' => 'required|string|max:64', 'amount_cents' => 'required|integer|min:0',
            'tax_code' => 'sometimes|nullable|string|max:32', 'tax_rate_bp' => 'sometimes|nullable|integer|min:0|max:10000',
            'file_id' => 'sometimes|nullable|string|max:64', 'url' => 'sometimes|nullable|string|max:500',
        ]);
        $st = $this->statements->submitInvoice($id, $this->subject($request), $in, $this->user($request));
        $this->audit->log($request, 'settlement.invoice', 'statement', $st->statement_no, null, $in);

        return Api::ok($this->statements->present($st));
    }

    public function offset(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'amount_cents' => 'required|integer|min:1', 'wallet_code' => 'required|string|max:32', 'idempotency_key' => 'required|string|max:64',
        ]);
        $st = $this->statements->offset($id, $this->subject($request), (int) $in['amount_cents'], $in['wallet_code'], $in['idempotency_key'], $this->user($request));
        $this->audit->log($request, 'settlement.offset', 'statement', $st->statement_no, null, $in);

        return Api::ok($this->statements->present($st));
    }
}
