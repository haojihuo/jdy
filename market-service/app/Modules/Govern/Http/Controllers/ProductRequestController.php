<?php

namespace App\Modules\Govern\Http\Controllers;

use App\Http\Middleware\MarketContext;
use App\Modules\Govern\Services\Actions;
use App\Modules\Govern\Services\Appeals;
use App\Modules\Govern\Services\DueDeletion;
use App\Modules\Govern\Services\ProductRequests;
use App\Modules\Refund\Services\RefundPrep;
use App\Support\Api;
use App\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 平台「待我处理」：商品处理单、到期删除、申诉、各类待办数（契约 61 §4.3、§4.7） */
final class ProductRequestController extends Controller
{
    private const RULES = ['product_id' => 'required|integer|min:1', 'action' => 'required|string|max:48', 'reason_code' => 'required|string|max:32', 'reason' => 'required|string|max:500', 'internal_note' => 'nullable|string|max:500',
        'level' => 'nullable|string|max:12', 'evidence' => 'nullable|array|max:9', 'urgent' => 'nullable|boolean', 'version_id' => 'nullable|integer|min:1', 'stop_sale' => 'nullable|boolean', 'public_reason' => 'nullable|string|max:300', 'stranded_plan' => 'nullable|string|max:300'];

    public function __construct(private readonly ProductRequests $svc) {}

    public function index(Request $r): JsonResponse
    {
        return Api::ok($this->svc->list($r));
    }

    public function show(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->svc->show($id, MarketContext::userId($r)));
    }

    public function store(Request $r): JsonResponse
    {
        return Api::ok($this->svc->create($r, $r->validate(self::RULES)));
    }

    public function preview(Request $r): JsonResponse
    {
        return Api::ok($this->svc->preview($r->validate(self::RULES)));
    }

    public function approve(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['note' => 'nullable|string|max:500', 'ack_changes' => 'nullable|boolean']);

        return Api::ok($this->svc->approve($r, $id, $b['note'] ?? null, (bool) ($b['ack_changes'] ?? false)));
    }

    public function reject(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->svc->reject($r, $id, $r->validate(['note' => 'required|string|max:500'])['note']));
    }

    public function withdraw(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->svc->withdraw($r, $id));
    }

    public function executeDelete(Request $r, int $id, DueDeletion $due): JsonResponse
    {
        return Api::ok($due->byHand($r, $id));
    }

    public function appeals(Request $r, Appeals $appeals): JsonResponse
    {
        return Api::ok($appeals->list($r));
    }

    public function acceptAppeal(Request $r, int $id, Appeals $appeals): JsonResponse
    {
        return Api::ok($appeals->decide($r, $id, true, $this->decision($r)));
    }

    public function rejectAppeal(Request $r, int $id, Appeals $appeals): JsonResponse
    {
        return Api::ok($appeals->decide($r, $id, false, $this->decision($r)));
    }

    /** 顶部角标：product_requests 只数「我能批的」 */
    public function summary(Request $r, DueDeletion $due): JsonResponse
    {
        $me = MarketContext::userId($r);
        $open = DB::table('mkt_dual_reviews')->where('status', 'PENDING')->whereNotNull('product_id')->where('expires_at', '>', Clock::ts())->pluck('requested_by');

        return Api::ok(['product_requests' => $open->filter(fn ($u) => ! ProductRequests::same((int) $u, $me))->count(), 'appeals' => DB::table('mkt_product_appeals')->where('status', 'OPEN')->count(),
            'reviews' => DB::table('mkl_reviews')->where('open_key', 1)->whereIn('status', ['MANUAL', 'SIGN_FAILED'])->count(),
            'other_dual' => DB::table('mkt_dual_reviews')->where('status', 'PENDING')->whereNull('product_id')->count(),
            'after_sales' => DB::table('mka_after_sales')->whereIn('status', ['PLATFORM_ARBITRATION', 'REFUND_REVIEW', 'REFUND_FAILED'])->count(), 'due_deletes' => count($due->due()), 'refunds_stuck' => RefundPrep::stuckCount()]);
    }

    /** 原因分类、动作、轻重的叫法，页面不自己写 */
    public function options(): JsonResponse
    {
        $kv = static fn (array $m): array => array_map(static fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys($m), $m);

        return Api::ok(['actions' => $kv(array_intersect_key(Actions::LABELS, array_flip(Actions::REQUESTABLE))), 'reasons' => array_map(static fn ($x) => $x + ['urgent' => in_array($x['value'], Actions::URGENT_REASONS, true)], $kv(Actions::REASONS)),
            'levels' => $kv(Actions::LEVELS), 'statuses' => $kv(Actions::STATUS), 'request_statuses' => $kv(Actions::REQUEST_STATUS)]);
    }

    private function decision(Request $r): array
    {
        return $r->validate(['reply' => 'required|string|max:500', 'short_handed' => 'nullable|boolean', 'short_handed_reason' => 'nullable|string|max:500']);
    }
}
