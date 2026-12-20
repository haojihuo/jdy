<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\FinanceService;
use App\Billing\OrderRefundService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamClient;
use App\Billing\Upstream\UpstreamSync;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 平台端财务（§5.4）：调账、后台入账（双人）、对公转账审核（单人：发起方是企业）、退款（只退现金、原路、双人）。全部记审计。
 * 返回形状按平台端页面的 overlay/vueweb/src/typings/billing-admin.d.ts（Reviewable / WalletAdjustment / AdminCredit / Transfer / Refund）。
 */
class FinanceAdminController extends Controller
{
    public function __construct(
        private readonly FinanceService $finance,
        private readonly AuditLogger $audit,
        private readonly UpstreamClient $upstream,
    ) {}

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }

    /** 驳回 / 审批说明：页面传 reason，也认 note */
    private function note(Request $request): ?string
    {
        $in = $request->validate(['reason' => 'sometimes|nullable|string|max:255', 'note' => 'sometimes|nullable|string|max:255', 'remark' => 'sometimes|nullable|string|max:255']);

        return $in['reason'] ?? $in['note'] ?? $in['remark'] ?? null;
    }

    /** @return array{items: list<mixed>, total:int, page:int, limit:int} */
    private function page(Request $request, $q, callable $map): array
    {
        $in = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $limit = (int) ($in['per_page'] ?? $in['limit'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $total = (clone $q)->count();
        $items = $q->orderByDesc('id')->forPage($page, $limit)->get()->map($map)->all();
        $names = $this->names(array_values(array_unique(array_column($items, 'company_id'))));
        foreach ($items as &$it) {
            $it['company_name'] = $names[(int) $it['company_id']] ?? null;
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    /** @param list<int> $ids @return array<int, string> */
    private function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $out = [];
            foreach ((array) ($this->upstream->resolveNames($ids)['items'] ?? []) as $it) {
                $out[(int) ($it['company_id'] ?? 0)] = (string) ($it['company_name'] ?? '');
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    private function filtered(Request $request, string $table, array $fixed = [])
    {
        $q = DB::table($table)->where($fixed);
        if ($request->filled('status')) {
            $q->where('status', strtoupper((string) $request->query('status')));
        }
        if ($request->filled('company_id')) {
            $q->where('company_id', (int) $request->query('company_id'));
        }

        return $q;
    }

    // ---------------- 调账 ----------------

    public function adjustments(Request $request): JsonResponse
    {
        return Api::ok($this->page($request, $this->filtered($request, 'wallet_adjustments', ['kind' => 'ADJUST']), fn ($a) => $this->finance->presentAdjustment($a)));
    }

    /** {company_id, account: CASH|GIFT, amount_cents（正加负减；也可以给正数 + direction）, reason, gift_expires_at?} */
    public function requestAdjustment(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'required|integer|min:1',
            'account' => 'required|in:CASH,GIFT',
            'direction' => 'sometimes|in:INCREASE,DECREASE',
            'amount_cents' => 'required|integer|not_in:0',
            'reason' => 'required|string|max:255',
            'gift_expires_at' => 'sometimes|nullable|date',
        ]);
        $amount = (int) $in['amount_cents'];
        $direction = $in['direction'] ?? ($amount < 0 ? 'DECREASE' : 'INCREASE');
        $r = $this->finance->requestAdjustment((int) $in['company_id'], 'ADJUST', $in['account'], $direction, abs($amount), $in['reason'], $this->uid($request), null, $in['gift_expires_at'] ?? null);
        $this->audit->log($request, 'admin.adjustment.request', 'wallet_adjustment', $r['id'], null, $r);

        return Api::ok($r);
    }

    public function approveAdjustment(Request $request, int $id): JsonResponse
    {
        return $this->reviewAdjustment($request, $id, 'ADJUST', true);
    }

    public function rejectAdjustment(Request $request, int $id): JsonResponse
    {
        return $this->reviewAdjustment($request, $id, 'ADJUST', false);
    }

    // ---------------- 后台入账（ADMIN_CREDIT） ----------------

    public function credits(Request $request): JsonResponse
    {
        return Api::ok($this->page($request, $this->filtered($request, 'wallet_adjustments', ['kind' => 'ADMIN_CREDIT']), fn ($a) => $this->finance->presentAdjustment($a)));
    }

    /** {company_id, amount_cents, reason, voucher?, account?: CASH|GIFT} */
    public function credit(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'required|integer|min:1',
            'amount_cents' => 'required|integer|min:1',
            'account' => 'sometimes|in:CASH,GIFT',
            'reason' => 'required|string|max:255',
            'voucher' => 'sometimes|nullable|string|max:255',
        ]);
        $r = $this->finance->requestAdjustment((int) $in['company_id'], 'ADMIN_CREDIT', $in['account'] ?? 'CASH', 'INCREASE', (int) $in['amount_cents'], $in['reason'], $this->uid($request), $in['voucher'] ?? null);
        $this->audit->log($request, 'admin.credit.request', 'wallet_adjustment', $r['id'], null, $r);

        return Api::ok($r);
    }

    public function approveCredit(Request $request, int $id): JsonResponse
    {
        return $this->reviewAdjustment($request, $id, 'ADMIN_CREDIT', true);
    }

    public function rejectCredit(Request $request, int $id): JsonResponse
    {
        return $this->reviewAdjustment($request, $id, 'ADMIN_CREDIT', false);
    }

    private function reviewAdjustment(Request $request, int $id, string $kind, bool $approve): JsonResponse
    {
        $note = $this->note($request);
        $before = DB::table('wallet_adjustments')->where('id', $id)->first();
        if ($before === null || $before->kind !== $kind) {
            throw BillingException::notFound($kind === 'ADMIN_CREDIT' ? '入账单不存在' : '调账单不存在');
        }
        $r = $approve ? $this->finance->approveAdjustment($id, $this->uid($request), $note) : $this->finance->rejectAdjustment($id, $this->uid($request), $note);
        $this->audit->log($request, 'admin.'.($kind === 'ADMIN_CREDIT' ? 'credit' : 'adjustment').'.'.($approve ? 'approve' : 'reject'), 'wallet_adjustment', $id, $before, $r);

        return Api::ok($r);
    }

    // ---------------- 对公转账审核 ----------------

    public function transfers(Request $request): JsonResponse
    {
        $status = strtoupper((string) $request->query('status', 'PENDING_REVIEW'));
        $q = DB::table('recharges')->where('channel', 'BANK_TRANSFER');
        $map = ['PENDING_REVIEW' => ['SUBMITTED'], 'APPROVED' => ['PAID'], 'PENDING' => ['PENDING'], 'REJECTED' => ['REJECTED'], 'CLOSED' => ['CLOSED'], 'ALL' => null];
        if (! array_key_exists($status, $map)) {
            throw BillingException::invalid('INVALID_STATUS', '状态只能是 PENDING_REVIEW / APPROVED / PENDING / REJECTED / CLOSED / ALL');
        }
        if ($map[$status] !== null) {
            $q->whereIn('status', $map[$status]);
        }
        if ($request->filled('company_id')) {
            $q->where('company_id', (int) $request->query('company_id'));
        }

        return Api::ok($this->page($request, $q, fn ($r) => $this->presentTransfer($r)));
    }

    /** @return array<string, mixed> */
    private function presentTransfer(object $r): array
    {
        $out = $this->finance->presentRecharge($r);
        // 平台端状态：PENDING_REVIEW（回单已传）/ APPROVED / PENDING / REJECTED / CLOSED
        $out['status'] = $out['review_status'];

        return $out;
    }

    /**
     * {remark?}。入账金额固定是充值单金额（复核 P1-2）。为兼容旧页面仍接受 amount_cents，但必须等于充值单金额，
     * 不等就 422 AMOUNT_OVERRIDE_NOT_ALLOWED（实际到账不同：驳回让企业重下，或走双人调账）。
     */
    public function approveTransfer(Request $request, string $no): JsonResponse
    {
        $in = $request->validate(['amount_cents' => 'sometimes|nullable|integer|min:1']);
        $note = $this->note($request);
        $before = DB::table('recharges')->where('recharge_no', $no)->first();
        if ($before !== null && isset($in['amount_cents']) && (int) $in['amount_cents'] !== (int) $before->amount_cents) {
            throw BillingException::invalid('AMOUNT_OVERRIDE_NOT_ALLOWED', '审核不能改金额：只能按充值单金额入账。实际到账不同请驳回让企业重新提交，或走双人调账', [
                'recharge_cents' => (int) $before->amount_cents, 'got_cents' => (int) $in['amount_cents'],
            ]);
        }
        $this->finance->approveTransfer($no, $this->uid($request), $note);
        $r = $this->presentTransfer(DB::table('recharges')->where('recharge_no', $no)->first());
        $this->audit->log($request, 'admin.transfer.approve', 'recharge', $no, $before, $r);

        return Api::ok($r);
    }

    public function rejectTransfer(Request $request, string $no): JsonResponse
    {
        $note = $this->note($request);
        if ($note === null || $note === '') {
            throw BillingException::invalid('REASON_REQUIRED', '驳回要写原因');
        }
        $before = DB::table('recharges')->where('recharge_no', $no)->first();
        $this->finance->rejectTransfer($no, $this->uid($request), $note);
        $r = $this->presentTransfer(DB::table('recharges')->where('recharge_no', $no)->first());
        $this->audit->log($request, 'admin.transfer.reject', 'recharge', $no, $before, $r);

        return Api::ok($r);
    }

    // ---------------- 退款 ----------------

    public function refunds(Request $request): JsonResponse
    {
        return Api::ok($this->page($request, $this->filtered($request, 'refunds'), fn ($f) => $this->finance->presentRefund($f)));
    }

    /** 订单退款试算：?company_id=&order_no= → 能退多少、没用掉多少、权益会怎么处理（S13-5） */
    public function previewOrderRefund(Request $request): JsonResponse
    {
        $in = $request->validate(['company_id' => 'required|integer|min:1', 'order_no' => 'required|string|max:40']);

        return Api::ok(app(OrderRefundService::class)->preview((int) $in['company_id'], trim((string) $in['order_no'])));
    }

    /**
     * {company_id, amount_cents, reason, order_no?, recharge_no?, entitlement_handled?}
     * order_no 是套餐 / 资源包订单号时退到企业余额并收回权益；不能自动收回的要带 entitlement_handled=true（财务确认已人工处理）。
     */
    public function requestRefund(Request $request): JsonResponse
    {
        $in = $request->validate([
            'company_id' => 'required|integer|min:1',
            'amount_cents' => 'required|integer|min:1',
            'reason' => 'required|string|max:255',
            'recharge_no' => 'sometimes|nullable|string|max:40',
            'order_no' => 'sometimes|nullable|string|max:40',
            'entitlement_handled' => 'sometimes|boolean',
        ]);
        $r = $this->finance->requestRefund((int) $in['company_id'], (int) $in['amount_cents'], $in['reason'], $in['recharge_no'] ?? null, $this->uid($request), $in['order_no'] ?? null, (bool) ($in['entitlement_handled'] ?? false));
        $this->audit->log($request, 'admin.refund.request', 'refund', $r['id'], null, $r);

        return Api::ok($r);
    }

    public function approveRefund(Request $request, int $id): JsonResponse
    {
        $note = $this->note($request);
        $before = DB::table('refunds')->where('id', $id)->first();
        $r = $this->finance->reviewRefund($id, true, $this->uid($request), $note);
        if (($r['kind'] ?? '') === 'ORDER' && $r['entitlement_action'] === 'REVOKE') {
            app(UpstreamSync::class)->syncCompany((int) $r['company_id']); // 套餐变了：写回上游，失败由 billing:settle 重试
        }
        $this->audit->log($request, 'admin.refund.approve', 'refund', $id, $before, $r);

        return Api::ok($r);
    }

    public function rejectRefund(Request $request, int $id): JsonResponse
    {
        $note = $this->note($request);
        $before = DB::table('refunds')->where('id', $id)->first();
        $r = $this->finance->reviewRefund($id, false, $this->uid($request), $note);
        $this->audit->log($request, 'admin.refund.reject', 'refund', $id, $before, $r);

        return Api::ok($r);
    }
}
