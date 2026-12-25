<?php

namespace App\Modules\Promotion\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Core\Services\DualReview;
use App\Modules\Promotion\Services\Promotions;
use App\Modules\Refund\Services\RefundSwitches;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 付费推广：伙伴端（买位置、付款、取消）、平台端（审核通过；驳回退款走双人审核；改位置价格） */
final class PromotionController extends Controller
{
    public function __construct(private readonly Promotions $svc) {}

    public function slots(Request $r): JsonResponse
    {
        Ctx::requireSeller($r);
        $out = array_map(fn ($s) => (array) $s, $this->svc->slots());
        if ($r->filled('slot_id')) {
            return Api::ok(['slots' => $out, 'availability' => $this->svc->availability((int) $r->query('slot_id'))]);
        }

        return Api::ok(['slots' => $out]);
    }

    public function index(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin', 'product_ops', 'finance');
        $q = DB::table('mkm_campaigns')->where('partner_subject_id', (int) $s['subject_id'])->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($c) => $this->svc->shape($c)));
    }

    public function store(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin', 'finance');
        $in = $r->validate(['product_id' => 'required|integer|min:1', 'slot_id' => 'required|integer|min:1', 'start_date' => 'required|date_format:Y-m-d', 'days' => 'required|integer|min:1|max:366']);

        return Api::ok($this->svc->create($s, Ctx::companyId($r), Ctx::userId($r), $in));
    }

    public function show(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->own($r, $no)));
    }

    public function cancel(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->svc->cancel($this->own($r, $no, 'partner_admin', 'finance'))));
    }

    /** 伙伴付完款回到页面时主动查一次（不等回调） */
    public function refresh(Request $r, string $no): JsonResponse
    {
        $c = $this->own($r, $no);
        $this->svc->sync($c);

        return Api::ok($this->svc->shape($this->svc->byNo($no)));
    }

    // ---------- 平台 ----------
    public function adminIndex(Request $r): JsonResponse
    {
        $q = DB::table('mkm_campaigns')->orderByDesc('id');
        foreach (['status', 'partner_subject_id', 'product_id', 'placement'] as $k) {
            $r->filled($k) && $q->where($k, $r->query($k));
        }

        return Api::ok(Api::page($q, $r, fn ($c) => $this->svc->shape($c)));
    }

    public function adminShow(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->svc->byNo($no)));
    }

    public function approve(Request $r, string $no): JsonResponse
    {
        $in = $r->validate(['note' => 'nullable|string|max:500']);

        return Api::ok($this->svc->shape($this->svc->approve($this->svc->byNo($no), Ctx::userId($r), $in['note'] ?? null)));
    }

    /** 驳回 = 全额退款：发起双人审核，另一位平台管理员在 /market/admin/dual-reviews/{id}/approve 复核后执行 */
    public function reject(Request $r, string $no, DualReview $dual): JsonResponse
    {
        $c = $this->svc->byNo($no);
        if (! in_array($c->status, ['IN_REVIEW', 'APPROVED'], true)) {
            throw MarketException::stateConflict((string) $c->status, ['IN_REVIEW', 'APPROVED'], '只有待审核或未开始的推广能驳回退款');
        }
        $in = $r->validate(['reason' => 'required|string|max:500']);
        RefundSwitches::assert('promo_reject', $c->paid_at, '驳回推广并退款暂未开放，请走平台特批');
        $id = $dual->request($r, 'MS2_PROMO_REJECT', 'promotion', $c->campaign_no, ['campaign_no' => $c->campaign_no, 'amount_cents' => (int) $c->amount_cents], $in['reason']);

        return Api::ok(['dual_review_id' => $id, 'status' => 'PENDING_REVIEW']);
    }

    public function updateSlot(Request $r, int $id): JsonResponse
    {
        $in = $r->validate(['name' => 'nullable|string|max:64', 'price_per_day_cents' => 'nullable|integer|min:0', 'boost_bp' => 'nullable|integer|min:0|max:1500',
            'capacity' => 'nullable|integer|min:0|max:3', 'status' => 'nullable|string|in:ACTIVE,DISABLED']);
        $n = DB::table('mkm_slots')->where('id', $id)->update(array_filter($in, fn ($v) => $v !== null) + ['updated_at' => now()]);
        if ($n !== 1) {
            throw MarketException::notFound('推广位不存在');
        }

        return Api::ok((array) DB::table('mkm_slots')->where('id', $id)->first());
    }

    private function own(Request $r, string $no, string ...$roles): object
    {
        $s = Ctx::requireSeller($r, ...($roles ?: ['partner_admin', 'product_ops', 'finance']));
        $c = $this->svc->byNo($no);
        if ((int) $c->partner_subject_id !== (int) $s['subject_id']) {
            throw MarketException::notFound('推广活动不存在');
        }

        return $c;
    }
}
