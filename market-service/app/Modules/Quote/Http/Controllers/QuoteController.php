<?php

namespace App\Modules\Quote\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Quote\Services\Quotes;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 询价：买家（企业管理员提，财务接受）、伙伴（自己商品的需求单）、平台（自营商品的需求单 + 全量查看） */
final class QuoteController extends Controller
{
    private const QUOTE_RULES = ['price_cents' => 'required|integer|min:1|max:100000000000', 'base_sku_id' => 'nullable|integer|min:1', 'valid_days' => 'nullable|integer|min:1|max:365',
        'name' => 'nullable|string|max:64', 'period_months' => 'nullable|integer|min:1|max:120', 'seats' => 'nullable|integer|min:1|max:100000', 'qty' => 'nullable|integer|min:1|max:10000',
        'milestones' => 'nullable|array|max:10', 'milestones.*.name' => 'required_with:milestones|string|max:64', 'milestones.*.pct' => 'required_with:milestones|numeric|min:1|max:100',
        'note' => 'nullable|string|max:2000'];

    public function __construct(private readonly Quotes $svc) {}

    // ---------- 买家 ----------
    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mkq_requests')->where('company_id', Ctx::companyId($r))->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($x) => $this->svc->shape($x, false)));
    }

    public function store(Request $r): JsonResponse
    {
        Ctx::requireAdmin($r);
        $in = $r->validate(['product_id' => 'required|integer|min:1', 'qty' => 'nullable|integer|min:1|max:10000', 'budget_cents' => 'nullable|integer|min:0',
            'requirement' => 'required|string|max:5000', 'contact' => 'nullable|string|max:128']);

        return Api::ok($this->svc->shape($this->svc->createRequest(Ctx::companyId($r), Ctx::userId($r), $in)));
    }

    public function show(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->buyerOwn($r, $no)));
    }

    public function buyerAct(Request $r, string $no, string $act): JsonResponse
    {
        $rq = $this->buyerOwn($r, $no);
        $in = $r->validate(['quote_no' => ($act === 'close' ? 'nullable' : 'required').'|string|max:32']);
        if ($act === 'accept') {
            Ctx::requireFinance($r);
            $res = $this->svc->accept($rq, (string) ($in['quote_no'] ?? ''));

            return Api::ok(['request' => $this->svc->shape($this->svc->request((int) $rq->id)), 'sku_id' => $res['sku_id']]);
        }
        Ctx::requireAdmin($r);

        return Api::ok($this->svc->shape($act === 'decline' ? $this->svc->decline($rq, (string) ($in['quote_no'] ?? '')) : $this->svc->close($rq)));
    }

    // ---------- 伙伴 ----------
    public function partnerIndex(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'sales', 'partner_admin', 'product_ops');
        $q = DB::table('mkq_requests')->where('owner_partner_id', (int) $s['subject_id'])->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($x) => $this->svc->shape($x, false, 'partner')));
    }

    public function partnerShow(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->partnerOwn($r, $no), true, 'partner'));
    }

    public function partnerQuote(Request $r, string $no): JsonResponse
    {
        $rq = $this->partnerOwn($r, $no);

        return Api::ok($this->svc->sendQuote($rq, Ctx::userId($r), $r->validate(self::QUOTE_RULES)));
    }

    /** 撤回已发出的报价 / 婉拒这个询价（要写原因，买家会看到） */
    public function partnerAct(Request $r, string $no, string $act): JsonResponse
    {
        return Api::ok($this->svc->shape($this->sellerAct($r, $this->partnerOwn($r, $no), $act), true, 'partner'));
    }

    private function sellerAct(Request $r, object $rq, string $act): object
    {
        if ($act === 'withdraw') {
            return $this->svc->withdraw($rq, (string) $r->validate(['quote_no' => 'required|string|max:32'])['quote_no']);
        }

        return $this->svc->close($rq, 'DECLINED', (string) $r->validate(['reason' => 'required|string|max:500'])['reason']);
    }

    // ---------- 平台 ----------
    public function adminIndex(Request $r): JsonResponse
    {
        $q = DB::table('mkq_requests')->orderByDesc('id');
        foreach (['status', 'company_id', 'owner_partner_id', 'product_id'] as $k) {
            $r->filled($k) && $q->where($k, $r->query($k));
        }
        $r->filled('q') && $q->where('request_no', 'like', '%'.addcslashes((string) $r->query('q'), '%_\\').'%');

        return Api::ok(Api::page($q, $r, fn ($x) => $this->svc->shape($x, false, 'admin')));
    }

    public function adminShow(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->svc->byNo($no), true, 'admin'));
    }

    /** 平台只给自营商品报价（伙伴商品由伙伴报） */
    public function adminQuote(Request $r, string $no): JsonResponse
    {
        $rq = $this->svc->byNo($no);
        if ((int) $rq->owner_partner_id !== 0) {
            throw MarketException::staffForbidden('伙伴商品由伙伴报价');
        }

        return Api::ok($this->svc->sendQuote($rq, Ctx::userId($r), $r->validate(self::QUOTE_RULES)));
    }

    /** 自营商品：撤回报价 / 婉拒；close = 监管关闭（任何商品都行，要写原因，留审计） */
    public function adminAct(Request $r, string $no, string $act): JsonResponse
    {
        $rq = $this->svc->byNo($no);
        if ($act === 'close') {
            $reason = (string) $r->validate(['reason' => 'required|string|max:500'])['reason'];
            $out = $this->svc->close($rq, 'CLOSED', $reason);
            app(AuditLogger::class)->log($r, 'quote.close', 'quote_request', $no, ['status' => $rq->status], ['status' => 'CLOSED'], Ctx::userId($r), 0, $reason);

            return Api::ok($this->svc->shape($out, true, 'admin'));
        }
        if ((int) $rq->owner_partner_id !== 0) {
            throw MarketException::staffForbidden('伙伴商品的报价由伙伴处理');
        }

        return Api::ok($this->svc->shape($this->sellerAct($r, $rq, $act), true, 'admin'));
    }

    private function buyerOwn(Request $r, string $no): object
    {
        $rq = $this->svc->byNo($no);
        if ((int) $rq->company_id !== Ctx::companyId($r)) {
            throw MarketException::notFound('需求单不存在');
        }

        return $rq;
    }

    private function partnerOwn(Request $r, string $no): object
    {
        $s = Ctx::requireSeller($r, 'sales', 'partner_admin', 'product_ops');
        $rq = $this->svc->byNo($no);
        if ((int) $rq->owner_partner_id !== (int) $s['subject_id'] || (int) $rq->owner_partner_id === 0) {
            throw MarketException::notFound('需求单不存在');
        }

        return $rq;
    }
}
