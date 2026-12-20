<?php

namespace App\Modules\Distribution\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Distribution\Services\Distribution;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴端分销（Q4-分销接口.md §4.1）：/api/v1/market/partner/distribution/*（market.web）。伙伴主体只由网关上下文推导（seller-context），不收前端传的主体 id。
 *   卖家：settings（自己的可分销商品 + 比例）、PUT settings/{product_id}（团队角色 owner / partner_admin / product_ops）
 *   分销人（正常状态伙伴：有 ACTIVE / GRACE 身份、没被平台冻结 / 除名）：catalog、links、orders、stats
 */
final class PartnerController extends Controller
{
    public function __construct(private readonly Distribution $dist, private readonly AuditLogger $audit) {}

    /** @return array<string, mixed> */
    private function distributor(Request $r): array
    {
        Distribution::assertEnabled();
        $s = Ctx::requireSeller($r);
        $ok = false;
        foreach ((array) ($s['memberships'] ?? []) as $m) {
            $flags = array_map('strtoupper', (array) ($m['flags'] ?? []));
            if (in_array(strtoupper((string) ($m['status'] ?? '')), ['ACTIVE', 'GRACE'], true) && array_intersect(['PLATFORM_FROZEN', 'EXPELLED'], $flags) === []) {
                $ok = true;
            }
        }
        if (! $ok) {
            throw new MarketException('PARTNER_NOT_ACTIVE', '只有正常合作中的服务商能做分销', 403);
        }

        return $s;
    }

    public function settings(Request $r): JsonResponse
    {
        Distribution::assertEnabled();
        $s = Ctx::requireSeller($r, 'partner_admin', 'product_ops');
        $q = DB::table('mkt_products')->where('owner_partner_id', (int) $s['subject_id'])->whereNotIn('status', ['DELETED'])->orderByDesc('id');
        $items = [];
        foreach ($q->limit(500)->get() as $p) {
            if (Distribution::eligible($p)) {
                $items[] = $this->dist->presentSetting($p, DB::table('mkt_dist_settings')->where('product_id', $p->id)->first());
            }
        }

        return Api::ok(['items' => $items, 'max_rate_pct' => (int) config('market_distribution.max_rate_pct', 30)]);
    }

    public function updateSetting(Request $r, int $productId): JsonResponse
    {
        Distribution::assertEnabled();
        $s = Ctx::requireSeller($r, 'partner_admin', 'product_ops');
        $in = $r->validate(['rate_pct' => 'required|integer|min:0|max:'.(int) config('market_distribution.max_rate_pct', 30), 'enabled' => 'required|boolean']);
        $res = $this->dist->setRate((int) $s['subject_id'], $productId, (int) $in['rate_pct'], (bool) $in['enabled'], Ctx::userId($r));
        $this->audit->log($r, 'distribution.setting', 'product', $productId, $res['before'], ['rate_pct' => (int) $in['rate_pct'], 'enabled' => (bool) $in['enabled']]);

        return Api::ok($res['after']);
    }

    public function catalog(Request $r): JsonResponse
    {
        $s = $this->distributor($r);
        $sid = (int) $s['subject_id'];
        $q = Distribution::catalogQuery($sid)->orderByDesc('s.rate_pct')->orderByDesc('p.id');
        if ($r->filled('keyword')) {
            $q->where('p.title', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $r->query('keyword')).'%');
        }
        match ((string) $r->query('kind', '')) {
            'theme' => $q->where('p.product_type', 'TEMPLATE')->where('p.template_subtype', 'site_theme'),
            'section' => $q->where('p.product_type', 'TEMPLATE')->where('p.template_subtype', 'site_section'),
            'service' => $q->where('p.product_type', 'SERVICE'),
            default => null,
        };
        $mine = DB::table('mkt_dist_links')->where('distributor_partner_id', $sid)->get()->keyBy('product_id');

        return Api::ok(Api::page($q, $r, function ($p) use ($mine) {
            $price = (int) DB::table('mkt_skus')->where('product_id', $p->id)->where('status', 'ACTIVE')->min('list_price_cents');
            $link = $mine[$p->id] ?? null;

            return ['product_id' => (int) $p->id, 'product_code' => (string) $p->code, 'title' => $p->title, 'icon' => $p->icon, 'product_type' => $p->product_type, 'template_subtype' => $p->template_subtype,
                'eligible' => Distribution::eligible($p), 'price_from_cents' => $price, 'rate_pct' => (int) $p->rate_pct,
                'my_link' => $link !== null ? ['id' => (int) $link->id, 'url' => Distribution::url($link->code, (int) $p->id), 'status' => $link->status] : null];
        }));
    }

    public function createLink(Request $r): JsonResponse
    {
        $s = $this->distributor($r);
        $in = $r->validate(['product_id' => 'required|integer|min:1']);
        $link = $this->dist->link((int) $s['subject_id'], Ctx::companyId($r), (int) $in['product_id'], Ctx::userId($r));

        return Api::ok($this->presentLink($link, (string) ($s['name'] ?? '')));
    }

    public function links(Request $r): JsonResponse
    {
        $s = $this->distributor($r);
        $q = DB::table('mkt_dist_links')->where('distributor_partner_id', (int) $s['subject_id'])->orderByDesc('id');

        return Api::ok(Api::page($q, $r, fn ($l) => $this->presentLink($l, (string) ($s['name'] ?? '')) + Distribution::stats(null, (int) $l->id)));
    }

    public function orders(Request $r): JsonResponse
    {
        $s = $this->distributor($r);
        $q = Distribution::paidLines()->where('l.distributor_partner_id', (int) $s['subject_id'])->orderByDesc('l.id')
            ->select('l.*', 'o.paid_at', 'o.status as order_status');

        return Api::ok(Api::page($q, $r, fn ($l) => [
            'order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'buyer_ref' => substr(hash('sha256', 'buyer:'.$l->company_id), 0, 10),
            'product_id' => (int) $l->product_id, 'title' => $l->title, 'status' => $l->status, 'order_status' => $l->order_status, 'pay_cents' => (int) $l->pay_cents,
            'refunded_cents' => (int) $l->refunded_cents, 'dist_rate_bp' => (int) $l->dist_rate_bp,
            'est_commission_cents' => Distribution::estimate(\App\Modules\Trade\Services\Settlement::basis($l), (int) $l->commission_bp, (int) $l->dist_rate_bp),
            'paid_at' => $l->paid_at,
        ]));
    }

    public function stats(Request $r): JsonResponse
    {
        $s = $this->distributor($r);
        $in = $r->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date']);

        return Api::ok(Distribution::stats((int) $s['subject_id'], null, null, $in['from'] ?? null, $in['to'] ?? null));
    }

    /** @return array<string, mixed> */
    private function presentLink(object $l, string $distributorName): array
    {
        $p = DB::table('mkt_products')->where('id', $l->product_id)->first();
        $price = (int) DB::table('mkt_skus')->where('product_id', $l->product_id)->where('status', 'ACTIVE')->min('list_price_cents');

        // FD7：带 product_code（市场商品编码），Q5 用它打开 /app-market/detail?code=；product_id 照旧保留（兼容）
        return ['id' => (int) $l->id, 'code' => $l->code, 'url' => Distribution::url($l->code, (int) $l->product_id), 'product_id' => (int) $l->product_id,
            'product_code' => $p !== null ? (string) $p->code : null, 'product_title' => $p->title ?? '',
            'status' => $l->status, 'created_at' => $l->created_at,
            'poster' => ['title' => $p->title ?? '', 'icon' => $p->icon ?? null, 'price_from_cents' => $price, 'distributor_name' => $distributorName,
                'rate_pct' => (int) (DB::table('mkt_dist_settings')->where('product_id', $l->product_id)->value('rate_pct') ?? 0)]];
    }
}
