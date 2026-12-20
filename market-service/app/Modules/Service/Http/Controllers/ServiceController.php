<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Service\Services\WorkOrders;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 服务工单（契约 §3：/market/services、/market/partner/service-orders、/market/admin/services）。
 * 买家：看本企业工单；验收 / 驳回要企业管理员；取消、终止（涉及退款）要财务权限（10 D8）。
 * 伙伴：工单的 owner_partner_id 必须是当前企业的伙伴主体（不收前端传的伙伴 id）；团队角色 sales / engineer / partner_admin。
 * 已售服务的履约不受 service_products 开关影响（同契约 §0.2「已售授权不受开关影响」），所以这里不挂 feature 中间件。
 */
final class ServiceController extends Controller
{
    public function __construct(private readonly WorkOrders $svc) {}

    // ---------- 买家 ----------
    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mkv_work_orders')->where('company_id', Ctx::companyId($r))->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));
        $r->filled('no') && $q->where('wo_no', $r->query('no'));

        return Api::ok(Api::page($q, $r, fn ($w) => $this->svc->shape($w, false)));
    }

    public function show(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->buyerOwn($r, $no)));
    }

    public function buyerAct(Request $r, string $no, string $act): JsonResponse
    {
        $wo = $this->buyerOwn($r, $no);
        $uid = Ctx::userId($r);
        in_array($act, ['cancel', 'terminate', 'respond-terminate'], true) ? Ctx::requireFinance($r) : Ctx::requireAdmin($r);
        $in = $r->validate(['milestone_no' => 'nullable|integer|min:1', 'reason' => 'nullable|string|max:2000', 'ratio_bp' => 'nullable|integer|min:0|max:10000',
            'decision' => 'nullable|string|in:agree,disagree,withdraw']);
        $reason = (string) ($in['reason'] ?? '');
        $wo = match ($act) {
            'accept' => $this->svc->acceptMilestone($wo, (int) ($in['milestone_no'] ?? 0), 'buyer', $uid),
            'reject' => $this->svc->rejectMilestone($wo, (int) ($in['milestone_no'] ?? 0), $uid, $this->need($reason, '请填写驳回原因')),
            'cancel' => $this->svc->buyerCancel($wo, $uid, $reason ?: '买家取消'),
            'skip-delegation' => $this->svc->skipDelegation($wo, $uid),
            'start' => $this->svc->start($wo, 'buyer', $uid),
            'terminate' => $this->svc->requestTerminate($wo, 'buyer', $uid, (int) ($in['ratio_bp'] ?? 0), $this->need($reason, '请填写终止原因')),
            'respond-terminate' => $this->svc->respondTerminate($wo, 'buyer', $uid, (string) ($in['decision'] ?? 'disagree')),
            'intervene' => $this->svc->intervene($wo, 'buyer', $uid, $this->need($reason, '请说明需要平台介入的原因')),
        };

        return Api::ok($this->svc->shape($wo));
    }

    // ---------- 伙伴 ----------
    public function partnerIndex(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'sales', 'engineer', 'partner_admin', 'product_ops');
        $q = DB::table('mkv_work_orders')->where('owner_partner_id', (int) $s['subject_id'])->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));
        $r->filled('no') && $q->where('wo_no', $r->query('no'));

        return Api::ok(Api::page($q, $r, fn ($w) => $this->svc->shape($w, false)));
    }

    public function partnerShow(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->partnerOwn($r, $no)));
    }

    public function partnerAct(Request $r, string $no, string $act): JsonResponse
    {
        $wo = $this->partnerOwn($r, $no, 'sales', 'engineer', 'partner_admin');

        return Api::ok($this->svc->shape($this->sellerAct($r, $wo, $act)));
    }

    /** 服务方动作：伙伴自己的工单；平台自营的由平台管理员操作（adminAct） */
    private function sellerAct(Request $r, object $wo, string $act): object
    {
        $uid = Ctx::userId($r);
        $in = $r->validate(['milestone_no' => 'nullable|integer|min:1', 'reason' => 'nullable|string|max:2000', 'ratio_bp' => 'nullable|integer|min:0|max:10000',
            'scheduled_start_at' => 'nullable|date', 'deliverable' => 'nullable|array', 'deliverable.note' => 'nullable|string|max:5000',
            'deliverable.files' => 'nullable|array|max:20', 'mandays' => 'nullable|numeric|min:0|max:10000', 'decision' => 'nullable|string|in:agree,disagree,withdraw']);
        $reason = (string) ($in['reason'] ?? '');
        return match ($act) {
            'accept' => $this->svc->partnerAccept($wo, $uid, $in['scheduled_start_at'] ?? null),
            'reject' => $this->svc->partnerReject($wo, $uid, $this->need($reason, '请填写拒单原因')),
            'start' => $this->svc->start($wo, 'partner', $uid),
            'submit' => $this->svc->submitMilestone($wo, (int) ($in['milestone_no'] ?? 0), $uid, (array) ($in['deliverable'] ?? []), isset($in['mandays']) ? (float) $in['mandays'] : null),
            'terminate' => $this->svc->requestTerminate($wo, 'partner', $uid, (int) ($in['ratio_bp'] ?? 0), $this->need($reason, '请填写终止原因')),
            'respond-terminate' => $this->svc->respondTerminate($wo, 'partner', $uid, (string) ($in['decision'] ?? 'disagree')),
            'intervene' => $this->svc->intervene($wo, 'partner', $uid, $this->need($reason, '请说明需要平台介入的原因')),
        };
    }

    // ---------- 平台 ----------
    public function adminIndex(Request $r): JsonResponse
    {
        $q = DB::table('mkv_work_orders')->orderByDesc('id');
        foreach (['status', 'company_id', 'owner_partner_id', 'order_no'] as $k) {
            $r->filled($k) && $q->where($k, $r->query($k));
        }
        $r->filled('no') && $q->where('wo_no', $r->query('no'));

        return Api::ok(Api::page($q, $r, fn ($w) => $this->svc->shape($w, false)));
    }

    public function adminShow(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->byNo($no)));
    }

    /** 平台裁定（介入中）：continue / accept / terminate（定伙伴保留比例） */
    public function arbitrate(Request $r, string $no): JsonResponse
    {
        $in = $r->validate(['decision' => 'required|string|in:continue,accept,terminate', 'ratio_bp' => 'nullable|required_if:decision,terminate|integer|min:0|max:10000',
            'note' => 'required|string|max:2000']);

        return Api::ok($this->svc->shape($this->svc->arbitrate($this->byNo($no), Ctx::userId($r), $in['decision'], isset($in['ratio_bp']) ? (int) $in['ratio_bp'] : null, $in['note'])));
    }

    /** 平台自营服务（没有伙伴）的履约动作；伙伴的工单平台不代做，只能裁定 */
    public function adminAct(Request $r, string $no, string $act): JsonResponse
    {
        $wo = $this->byNo($no);
        if ((int) $wo->owner_partner_id !== 0) {
            throw MarketException::staffForbidden('伙伴的服务由伙伴履约，平台只在介入时裁定');
        }
        $after = $this->sellerAct($r, $wo, $act);
        app(AuditLogger::class)->log($r, 'service.'.$act, 'service_order', $no, ['status' => $wo->status], ['status' => $after->status], Ctx::userId($r));

        return Api::ok($this->svc->shape($after));
    }

    // ---------- 工具 ----------
    private function byNo(string $no): object
    {
        return DB::table('mkv_work_orders')->where('wo_no', $no)->first() ?? throw MarketException::notFound('服务工单不存在');
    }

    private function buyerOwn(Request $r, string $no): object
    {
        $wo = $this->byNo($no);
        if ((int) $wo->company_id !== Ctx::companyId($r)) {
            throw MarketException::notFound('服务工单不存在');
        }

        return $wo;
    }

    private function partnerOwn(Request $r, string $no, string ...$roles): object
    {
        $s = Ctx::requireSeller($r, ...($roles ?: ['sales', 'engineer', 'partner_admin', 'product_ops']));
        $wo = $this->byNo($no);
        if ((int) $wo->owner_partner_id !== (int) $s['subject_id']) {
            throw MarketException::notFound('服务工单不存在');
        }

        return $wo;
    }

    private function need(string $v, string $msg): string
    {
        return trim($v) !== '' ? $v : throw MarketException::validation(['reason' => [$msg]]);
    }
}
