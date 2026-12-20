<?php

namespace App\Modules\AfterSale\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\AfterSale\Services\AfterSales;
use App\Modules\AfterSale\Services\Compensations;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 售后：企业端（财务）、伙伴端（售后归属伙伴；角色 sales / product_ops）、平台端（自营处理、介入裁定、重试、先行赔付） */
final class AfterSaleController extends Controller
{
    public function __construct(private readonly AfterSales $svc, private readonly Compensations $comp) {}

    // ---------- 企业端 ----------
    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mka_after_sales')->where('company_id', Ctx::companyId($r))->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));
        $r->filled('as_no') && $q->where('as_no', (string) $r->query('as_no')); // 通知里带的是售后单号

        return Api::ok(Api::page($q, $r, fn ($a) => AfterSales::shape($a)));
    }

    public function store(Request $r): JsonResponse
    {
        Ctx::requireFinance($r);
        $in = $r->validate(['order_no' => 'required|string|max:32', 'kind' => 'required|string|in:'.implode(',', AfterSales::KINDS), 'line_nos' => 'nullable|array|max:50',
            'line_nos.*' => 'integer|min:1', 'reason' => 'required|string|max:2000', 'evidence' => 'nullable|array|max:20', 'whole_order' => 'nullable|boolean']);

        return Api::ok($this->svc->create(Ctx::companyId($r), Ctx::userId($r), $in));
    }

    public function show(Request $r, int $id): JsonResponse
    {
        $a = $this->svc->get($id);
        if ((int) $a->company_id !== Ctx::companyId($r)) {
            throw MarketException::notFound('售后单不存在');
        }

        return Api::ok(AfterSales::shape($a, true));
    }

    public function buyerAct(Request $r, int $id, string $act): JsonResponse
    {
        Ctx::requireFinance($r);
        $a = $this->svc->get($id);
        if ((int) $a->company_id !== Ctx::companyId($r)) {
            throw MarketException::notFound('售后单不存在');
        }

        return Api::ok($this->svc->buyerAct($a, $act, Ctx::userId($r), $r->validate(['note' => 'nullable|string|max:2000'])));
    }

    // ---------- 伙伴端 ----------
    public function partnerIndex(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'sales', 'product_ops', 'partner_admin');
        $q = DB::table('mka_after_sales')->where('owner_partner_id', (int) $s['subject_id'])->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));
        $r->filled('as_no') && $q->where('as_no', (string) $r->query('as_no'));

        return Api::ok(Api::page($q, $r, fn ($a) => array_diff_key(AfterSales::shape($a), ['company_id' => 1])));
    }

    public function partnerShow(Request $r, int $id): JsonResponse
    {
        $a = $this->partnerOwn($r, $id);

        return Api::ok(array_diff_key(AfterSales::shape($a, true), ['company_id' => 1]));
    }

    public function partnerAct(Request $r, int $id, string $act): JsonResponse
    {
        $a = $this->partnerOwn($r, $id);
        $in = $r->validate(['note' => 'nullable|string|max:2000', 'evidence' => 'nullable|array|max:20']);

        return Api::ok($this->svc->partnerAct($a, $act, 'PARTNER', Ctx::userId($r), $in));
    }

    private function partnerOwn(Request $r, int $id): object
    {
        $s = Ctx::requireSeller($r, 'sales', 'product_ops', 'partner_admin');
        $a = $this->svc->get($id);
        if ((int) $a->owner_partner_id !== (int) $s['subject_id']) {
            throw MarketException::notFound('售后单不存在');
        }

        return $a;
    }

    // ---------- 平台端 ----------
    public function adminIndex(Request $r): JsonResponse
    {
        $q = DB::table('mka_after_sales')->orderByDesc('id');
        foreach (['status', 'kind', 'company_id', 'owner_partner_id', 'order_no', 'as_no'] as $f) {
            $r->filled($f) && $q->where($f, $r->query($f));
        }

        return Api::ok(Api::page($q, $r, fn ($a) => AfterSales::shape($a)));
    }

    public function adminShow(int $id): JsonResponse
    {
        return Api::ok(AfterSales::shape($this->svc->get($id), true));
    }

    /** 自营商品的「伙伴处理」由平台运营做；伙伴商品平台只能介入裁定 */
    public function adminAct(Request $r, int $id, string $act): JsonResponse
    {
        $a = $this->svc->get($id);
        $in = $r->validate(['note' => 'nullable|string|max:2000', 'evidence' => 'nullable|array|max:20', 'winner' => 'nullable|in:BUYER,PARTNER',
            'lines' => 'nullable|array', 'lines.*.line_no' => 'integer|min:1', 'lines.*.amount_cents' => 'integer|min:0', 'responsible' => 'nullable|in:PARTNER,PLATFORM,NONE']);
        $uid = Ctx::userId($r);

        return Api::ok(match ($act) {
            'arbitrate' => $this->svc->arbitrate($a, $uid, $in),
            'retry' => $this->svc->retry($a, $uid),
            'agree', 'repair', 'reject' => (int) $a->owner_partner_id === 0 ? $this->svc->partnerAct($a, $act, 'PLATFORM', $uid, $in)
                : throw MarketException::staffForbidden('伙伴商品的售后由伙伴处理，平台只能在介入阶段裁定'),
            default => throw MarketException::validation(['action' => ['不支持的操作']]),
        });
    }

    public function compensations(Request $r): JsonResponse
    {
        $q = DB::table('mka_compensations')->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($c) => Compensations::shape($c)));
    }

    public function createCompensation(Request $r): JsonResponse
    {
        $in = $r->validate(['order_no' => 'required|string|max:32', 'after_sale_id' => 'nullable|integer', 'lines' => 'required|array|min:1|max:50',
            'lines.*.line_no' => 'required|integer|min:1', 'lines.*.amount_cents' => 'required|integer|min:1', 'reason' => 'required|string|max:500']);

        return Api::ok($this->comp->request($r, $in, Ctx::userId($r)));
    }
}
