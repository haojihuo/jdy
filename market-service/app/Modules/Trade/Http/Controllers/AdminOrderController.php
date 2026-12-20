<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\License\Services\InstallRecovery;
use App\Modules\Trade\Services\Orders;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 平台端市场订单：检索（企业 / 伙伴 / 商品 / 状态）、详情（含伙伴分成）、关闭待支付单 */
final class AdminOrderController extends Controller
{
    public function __construct(private readonly Orders $orders) {}

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mkt_orders as o')->orderByDesc('o.id')->select('o.*');
        foreach (['company_id', 'status', 'kind', 'order_no'] as $f) {
            $r->filled($f) && $q->where('o.'.$f, $r->query($f));
        }
        // MKI：下单日期区间（含两端，按自然日）。MF2 订单页原来只能对当前页前端筛，翻页后条数不准
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $r->filled('from') && $q->where('o.created_at', '>=', $r->query('from').' 00:00:00');
        $r->filled('to') && $q->where('o.created_at', '<=', $r->query('to').' 23:59:59');
        if ($r->filled('owner_partner_id') || $r->filled('product_id')) {
            $q->whereExists(fn ($w) => $w->from('mkt_order_lines as l')->whereColumn('l.order_id', 'o.id')
                ->when($r->filled('owner_partner_id'), fn ($x) => $x->where('l.owner_partner_id', (int) $r->query('owner_partner_id')))
                ->when($r->filled('product_id'), fn ($x) => $x->where('l.product_id', (int) $r->query('product_id'))));
        }

        return Api::ok(Api::page($q, $r, fn ($o) => Orders::shape($o, false) + ['company_id' => (int) $o->company_id]));
    }

    public function show(string $no): JsonResponse
    {
        $o = DB::table('mkt_orders')->where('order_no', $no)->first() ?? throw MarketException::orderNotFound();

        return Api::ok(Orders::shape($o) + ['company_id' => (int) $o->company_id,
            'lines_full' => DB::table('mkt_order_lines')->where('order_id', $o->id)->orderBy('line_no')->get()->all(),
            'logs' => DB::table('mkt_order_logs')->where('order_no', $no)->orderBy('id')->get()->all(),
            'refunds' => DB::table('mkt_refunds')->where('order_no', $no)->orderBy('id')->get()->all()]);
    }

    /** 平台替客户重试安装，留审计 */
    public function retryInstall(Request $r, InstallRecovery $recovery, string $no, int $lineNo): JsonResponse
    {
        $l = DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', $lineNo)->first() ?? throw MarketException::orderNotFound();
        $res = $recovery->retryLine($l, Ctx::userId($r), '平台重试安装');
        app(AuditLogger::class)->log($r, 'order.install.retry', 'order', $no, null, $res + ['line_no' => $lineNo], Ctx::userId($r));

        return Api::ok($res);
    }

    public function close(Request $r, string $no): JsonResponse
    {
        $o = DB::table('mkt_orders')->where('order_no', $no)->first() ?? throw MarketException::orderNotFound();
        $b = $r->validate(['reason' => 'required|string|max:255']);

        return Api::ok(['order_no' => $no, 'status' => $this->orders->close($o, '平台关闭：'.$b['reason'], Ctx::userId($r))]);
    }
}
