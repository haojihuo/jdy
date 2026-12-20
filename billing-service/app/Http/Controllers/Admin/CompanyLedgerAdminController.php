<?php

namespace App\Http\Controllers\Admin;

use App\Billing\CustomerStats\BillingCustomerStats;
use App\Billing\Support\Api;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W3（A2 §3.2「套餐与账单」页签、C0 §3.8 末段）：平台端某企业的订单列表、钱包流水，只读。
 * 走现有平台端中间件（网关口令 + X-Platform-Admin: 1），网关 /api/v1/billing/admin/* 已整段转发，不用改网关。
 *
 *  GET /api/v1/billing/admin/companies/{id}/orders?page=&limit=&status=&type=
 *  GET /api/v1/billing/admin/companies/{id}/ledger?page=&limit=&biz_type=&from=&to=
 */
class CompanyLedgerAdminController extends Controller
{
    public function orders(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'page' => 'sometimes|integer|min:1|max:100000',
            'limit' => 'sometimes|integer|min:1|max:100',
            'status' => 'sometimes|nullable|string|in:PENDING,PAID,CANCELLED,CLOSED,REFUNDED,PARTIAL_REFUNDED',
            'type' => 'sometimes|nullable|string|max:16|regex:/^[A-Z_]+$/',
        ]);
        $page = (int) ($in['page'] ?? 1);
        $limit = (int) ($in['limit'] ?? 20);
        $q = DB::table('orders')->where('company_id', $id);
        if (! empty($in['status'])) {
            $q->where('status', $in['status']);
        }
        if (! empty($in['type'])) {
            $q->where('type', $in['type']);
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage($page, $limit)->get();
        $iso = fn ($v) => BillingCustomerStats::iso($v);

        $items = $rows->map(fn ($o) => [
            'order_no' => $o->order_no,
            'type' => $o->type,
            'edition_code' => $o->edition_code,
            'cycle' => $o->cycle,
            'sku_code' => $o->sku_code,
            'pack_code' => $o->pack_code,
            'qty' => (int) $o->qty,
            'months' => (int) $o->months,
            'list_cents' => (int) $o->list_cents,
            'credit_cents' => (int) $o->credit_cents,
            'payable_cents' => (int) $o->payable_cents,
            'paid_cash_cents' => (int) $o->paid_cash_cents,
            'paid_gift_cents' => (int) $o->paid_gift_cents,
            'status' => $o->status,
            'invoice_status' => $o->invoice_status,
            'created_by' => (int) $o->created_by,
            'created_at' => $iso($o->created_at),
            'paid_at' => $iso($o->paid_at),
            'fulfilled_at' => $iso($o->fulfilled_at),
            'cancelled_at' => $iso($o->cancelled_at),
        ])->all();

        return Api::ok(['company_id' => $id, 'items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    public function ledger(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'page' => 'sometimes|integer|min:1|max:100000',
            'limit' => 'sometimes|integer|min:1|max:100',
            'biz_type' => 'sometimes|nullable|string|max:32|regex:/^[A-Z_]+$/',
            'from' => 'sometimes|nullable|date',
            'to' => 'sometimes|nullable|date',
        ]);
        $page = (int) ($in['page'] ?? 1);
        $limit = (int) ($in['limit'] ?? 20);
        $q = DB::table('wallet_txns')->where('company_id', $id);
        if (! empty($in['biz_type'])) {
            $q->where('biz_type', $in['biz_type']);
        }
        if (! empty($in['from'])) {
            $q->where('created_at', '>=', Carbon::parse($in['from']));
        }
        if (! empty($in['to'])) {
            $to = $in['to'];
            $q->where('created_at', '<=', preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? Carbon::parse($to)->endOfDay() : Carbon::parse($to));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage($page, $limit)->get();

        // 每笔流水对企业三个账户（现金 / 赠送 / 冻结）的影响：贷 +、借 −
        $deltas = [];
        if ($rows->isNotEmpty()) {
            $entries = DB::table('wallet_entries')->where('company_id', $id)->whereIn('txn_no', $rows->pluck('txn_no')->all())
                ->whereIn('account', ['COMPANY_CASH', 'COMPANY_GIFT', 'COMPANY_FROZEN'])->get(['txn_no', 'account', 'direction', 'amount_cents']);
            foreach ($entries as $e) {
                $k = match ($e->account) { 'COMPANY_CASH' => 'cash_delta_cents', 'COMPANY_GIFT' => 'gift_delta_cents', default => 'frozen_delta_cents' };
                $deltas[$e->txn_no][$k] = ($deltas[$e->txn_no][$k] ?? 0) + ($e->direction === 'C' ? 1 : -1) * (int) $e->amount_cents;
            }
        }

        $items = $rows->map(fn ($t) => [
            'txn_no' => $t->txn_no,
            'biz_type' => $t->biz_type,
            'biz_no' => $t->biz_no,
            'amount_cents' => (int) $t->amount_cents,
            'cash_delta_cents' => (int) ($deltas[$t->txn_no]['cash_delta_cents'] ?? 0),
            'gift_delta_cents' => (int) ($deltas[$t->txn_no]['gift_delta_cents'] ?? 0),
            'frozen_delta_cents' => (int) ($deltas[$t->txn_no]['frozen_delta_cents'] ?? 0),
            'memo' => $t->memo,
            'operator_user_id' => (int) $t->operator_user_id,
            'created_at' => BillingCustomerStats::iso($t->created_at),
        ])->all();

        $w = DB::table('wallets')->where('company_id', $id)->first();

        return Api::ok([
            'company_id' => $id,
            'wallet' => [
                'cash_cents' => (int) ($w->cash_cents ?? 0),
                'gift_cents' => (int) ($w->gift_cents ?? 0),
                'frozen_cents' => (int) ($w->frozen_cents ?? 0),
            ],
            'items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit,
        ]);
    }
}
