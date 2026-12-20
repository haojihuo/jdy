<?php

namespace App\Modules\Distribution\Http\Controllers;

use App\Modules\Distribution\Services\Distribution;
use App\Modules\Trade\Services\Settlement;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 平台端分销（只读 + 停用链接；Q4-分销接口.md §4.1）：/api/v1/market/admin/distribution/*（market.admin）。
 * 钱（计提 / 冲销 / 追偿 / 卖家代扣 / 对账）看 billing /api/v1/billing/admin/commission/distribution。
 */
final class AdminController extends Controller
{
    public function report(Request $r): JsonResponse
    {
        $in = $r->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date',
            'distributor_partner_id' => 'sometimes|nullable|integer|min:1', 'product_id' => 'sometimes|nullable|integer|min:1']);
        $from = $in['from'] ?? null;
        $to = $in['to'] ?? null;
        $base = fn () => Distribution::paidLines()
            ->when($from, fn ($q) => $q->where('o.paid_at', '>=', $from))->when($to, fn ($q) => $q->where('o.paid_at', '<', $to.' 23:59:59'))
            ->when(! empty($in['distributor_partner_id']), fn ($q) => $q->where('l.distributor_partner_id', (int) $in['distributor_partner_id']))
            ->when(! empty($in['product_id']), fn ($q) => $q->where('l.product_id', (int) $in['product_id']));
        $group = function (string $col) use ($base) {
            $out = [];
            foreach ($base()->get(['l.'.$col.' as k', 'l.order_no', 'l.pay_cents', 'l.platform_borne_cents', 'l.owner_partner_id', 'l.commission_bp', 'l.dist_rate_bp', 'l.refunded_cents']) as $l) {
                $k = (int) $l->k;
                $out[$k] ??= ['id' => $k, 'lines' => 0, 'paid_cents' => 0, 'refunded_cents' => 0, 'est_commission_cents' => 0];
                $out[$k]['lines']++;
                $out[$k]['paid_cents'] += (int) $l->pay_cents;
                $out[$k]['refunded_cents'] += (int) $l->refunded_cents;
                $out[$k]['est_commission_cents'] += Distribution::estimate(Settlement::basis($l), (int) $l->commission_bp, (int) $l->dist_rate_bp);
            }
            usort($out, fn ($a, $b) => $b['paid_cents'] <=> $a['paid_cents']);

            return array_slice($out, 0, 200);
        };

        return Api::ok([
            'totals' => Distribution::stats(isset($in['distributor_partner_id']) ? (int) $in['distributor_partner_id'] : null, null,
                isset($in['product_id']) ? (int) $in['product_id'] : null, $from, $to),
            'by_distributor' => $group('distributor_partner_id'),
            'by_product' => $group('product_id'),
            'links' => DB::table('mkt_dist_links')->count(),
            'links_disabled' => DB::table('mkt_dist_links')->where('status', 'DISABLED')->count(),
        ]);
    }

    public function lines(Request $r): JsonResponse
    {
        $q = Distribution::paidLines()->orderByDesc('l.id')->select('l.*', 'o.paid_at', 'o.status as order_status');
        $r->filled('distributor_partner_id') && $q->where('l.distributor_partner_id', (int) $r->query('distributor_partner_id'));
        $r->filled('product_id') && $q->where('l.product_id', (int) $r->query('product_id'));

        return Api::ok(Api::page($q, $r, fn ($l) => [
            'order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'company_id' => (int) $l->company_id, 'product_id' => (int) $l->product_id, 'title' => $l->title,
            'owner_partner_id' => (int) $l->owner_partner_id, 'distributor_partner_id' => (int) $l->distributor_partner_id, 'dist_link_id' => (int) $l->dist_link_id,
            'dist_rate_bp' => (int) $l->dist_rate_bp, 'commission_bp' => (int) $l->commission_bp, 'pay_cents' => (int) $l->pay_cents, 'refunded_cents' => (int) $l->refunded_cents,
            'est_commission_cents' => Distribution::estimate(Settlement::basis($l), (int) $l->commission_bp, (int) $l->dist_rate_bp),
            'status' => $l->status, 'order_status' => $l->order_status, 'paid_at' => $l->paid_at, 'dist_clicked_at' => $l->dist_clicked_at,
        ]));
    }

    public function disable(Request $r, int $id, AuditLogger $audit): JsonResponse
    {
        $in = $r->validate(['reason' => 'required|string|min:2|max:255']);
        $l = DB::table('mkt_dist_links')->where('id', $id)->first() ?? throw MarketException::notFound('分销链接不存在');
        DB::table('mkt_dist_links')->where('id', $id)->update(['status' => 'DISABLED', 'disable_reason' => $in['reason'], 'updated_at' => now()]);
        $audit->log($r, 'distribution.link_disabled', 'dist_link', $id, ['status' => $l->status], ['status' => 'DISABLED'], 0, 0, $in['reason']);

        return Api::ok(['id' => $id, 'status' => 'DISABLED']);
    }
}
