<?php

namespace App\Http\Controllers;

use App\Billing\Commission\CommissionService;
use App\Billing\Commission\CommissionStatementService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴端推广收益的数据口（服务商体系 V2 · N2）：/api/v1/internal/billing/commission/subjects/{subjectId}/*，只认 partner-service 的专用口令。
 * partner-service 的 Modules/Commission 先按网关上下文确认「当前企业 = 这个伙伴主体」再调，billing 不收前端传的主体 id。
 */
class CommissionInternalController extends Controller
{
    public function __construct(
        private readonly CommissionService $commission,
        private readonly CommissionStatementService $statements,
    ) {}

    public function overview(Request $request, int $subjectId): JsonResponse
    {
        $cid = (int) $request->query('company_id', 0);

        return Api::ok($this->commission->overview($subjectId, $cid > 0 ? $cid : null));
    }

    public function items(Request $request, int $subjectId): JsonResponse
    {
        $in = $request->validate([
            'status' => 'sometimes|nullable|string|max:16', 'revenue_type' => 'sometimes|nullable|string|max:24', 'statement_id' => 'sometimes|nullable|integer|min:1',
            'from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date', 'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = DB::table('commission_items')->where('subject_id', $subjectId);
        foreach (['status', 'revenue_type', 'statement_id'] as $f) {
            if (! empty($in[$f])) {
                $q->where($f, $in[$f]);
            }
        }
        if (! empty($in['from'])) {
            $q->where('paid_at', '>=', $in['from']);
        }
        if (! empty($in['to'])) {
            $q->where('paid_at', '<', \Illuminate\Support\Carbon::parse($in['to'])->addDay());
        }
        $page = (int) ($in['page'] ?? 1);
        $size = (int) ($in['page_size'] ?? 20);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($i) => CommissionService::presentItem($i))->all(),
            'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function statements(Request $request, int $subjectId): JsonResponse
    {
        $in = $request->validate(['page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100']);
        // 驳回作废的账单不给伙伴看（明细已退回、下期重出）
        $q = DB::table('commission_statements')->where('subject_id', $subjectId)->where('status', '<>', 'REJECTED');
        $page = (int) ($in['page'] ?? 1);
        $size = (int) ($in['page_size'] ?? 20);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($s) => $this->statements->present($s))->all(),
            'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function statement(int $subjectId, int $id): JsonResponse
    {
        $s = DB::table('commission_statements')->where('id', $id)->where('subject_id', $subjectId)->where('status', '<>', 'REJECTED')->first()
            ?? throw BillingException::notFound('账单不存在');

        return Api::ok($this->statements->present($s, true));
    }
}
