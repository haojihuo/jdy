<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Core\Services\DualReview;
use App\Modules\Marketplace\Services\Marketplace;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

final class MarketplaceController extends Controller
{
    public function __construct(private readonly Marketplace $svc) {}

    public function mine(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin', 'finance');
        $sid = (int) $s['subject_id'];

        return Api::ok(['onboarding' => DB::table('mkx_onboardings')->where('subject_id', $sid)->first(),
            'switch_requests' => DB::table('mkx_switch_requests')->where('subject_id', $sid)->orderByDesc('id')->limit(50)->get()->all(),
            'invoice_lines' => $this->svc->invoiceLines($sid)]);
    }

    public function onboard(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin', 'finance');
        $in = $r->validate(['entity_name' => 'required|string|max:128', 'credit_code' => ['required', 'string', 'regex:/^[0-9A-HJ-NPQRTUWXY]{2}\d{6}[0-9A-HJ-NPQRTUWXY]{10}$/i'],
            'invoice_kind' => 'required|string|in:VAT_SPECIAL,VAT_NORMAL,NONE', 'contact_name' => 'required|string|max:64', 'contact_phone' => 'required|string|max:32']);

        return Api::ok($this->svc->onboard($s, Ctx::companyId($r), $in));
    }

    public function requestSwitch(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin');
        $in = $r->validate(['product_id' => 'required|integer|min:1', 'to_mode' => 'required|string|in:RESALE,MARKETPLACE', 'reason' => 'required|string|max:500']);

        return Api::ok($this->svc->requestSwitch($s, (int) $in['product_id'], $in['to_mode'], $in['reason']));
    }

    // ---------- 平台 ----------
    public function adminIndex(Request $r): JsonResponse
    {
        return Api::ok(['onboardings' => DB::table('mkx_onboardings')->orderByDesc('id')->limit(200)->get()->all(),
            'switch_requests' => DB::table('mkx_switch_requests')->orderByDesc('id')->limit(200)->get()->all()]);
    }

    public function reviewOnboarding(Request $r, int $subjectId): JsonResponse
    {
        $in = $r->validate(['decision' => 'required|string|in:approve,reject', 'note' => 'nullable|string|max:500', 'channel_ref' => 'nullable|string|max:128']);

        return Api::ok($this->svc->reviewOnboarding($subjectId, Ctx::userId($r), $in['decision'], $in['note'] ?? null, $in['channel_ref'] ?? null));
    }

    /** 切换收款模式：approve = 发起双人审核（另一位平台管理员复核后执行）；reject 直接驳回 */
    public function reviewSwitch(Request $r, string $no, DualReview $dual): JsonResponse
    {
        $req = DB::table('mkx_switch_requests')->where('request_no', $no)->first() ?? throw MarketException::notFound('切换申请不存在');
        $in = $r->validate(['decision' => 'required|string|in:approve,reject', 'reason' => 'required|string|max:500']);
        if ($in['decision'] === 'reject') {
            return Api::ok($this->svc->rejectSwitch($req, $in['reason']));
        }
        if ($req->status !== 'SUBMITTED') {
            throw MarketException::stateConflict((string) $req->status, ['SUBMITTED'], '申请已处理');
        }
        $id = $dual->request($r, 'MARKETPLACE_SWITCH', 'product', (string) $req->product_id, ['request_no' => $req->request_no, 'to_mode' => $req->to_mode], $in['reason']);
        $this->svc->markInReview($req, $id);

        return Api::ok(['dual_review_id' => $id, 'status' => 'IN_REVIEW']);
    }
}
