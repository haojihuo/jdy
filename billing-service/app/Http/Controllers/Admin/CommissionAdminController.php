<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Commission\CommissionRules;
use App\Billing\Commission\CommissionService;
use App\Billing\Commission\CommissionStatementService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端「推广佣金」（服务商体系 V2 · N2，product/20 V1–V3、V6）：/api/v1/billing/admin/commission/*，必须平台管理员。
 *   分成规则：查看当前版本 / 历史版本；修改双审：PUT rules = 提交变更单 → 另一位平台管理员 approve 才生成新版本，reject 要写原因（全部审计）；
 *   佣金明细、计提来源（含跳过原因、失败重试）；
 *   月度账单：出账（指定账期）、初审 / 复核（两人不同，复核通过入伙伴「推广收益」钱包）、驳回；欠款。
 */
class CommissionAdminController extends Controller
{
    public function __construct(
        private readonly CommissionRules $rules,
        private readonly CommissionService $commission,
        private readonly CommissionStatementService $statements,
        private readonly AuditLogger $audit,
    ) {}

    private function op(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }

    /** @return array{int,int} */
    private function paging(array $in): array
    {
        return [(int) ($in['page'] ?? 1), (int) ($in['page_size'] ?? 20)];
    }

    // ---------------- 规则 ----------------

    public function rules(Request $request): JsonResponse
    {
        $pending = $this->rules->pendingChange();

        return Api::ok($this->rules->present() + ['versions' => $this->rules->versions(), 'cooling_days' => (int) config('billing.commission.cooling_days', 15),
            'enabled' => CommissionService::enabled(), 'max_rate_bp' => CommissionRules::maxRateBp(), 'required_approvals' => CommissionRules::REQUIRED_APPROVALS,
            'pending_change' => $pending !== null ? $this->rules->presentChange($pending, $this->op($request)) : null]);
    }

    public function ruleVersion(int $version): JsonResponse
    {
        $set = DB::table('commission_rule_sets')->where('version', $version)->first() ?? throw BillingException::notFound('没有这个版本');

        return Api::ok($this->rules->present($set));
    }

    /** 提交规则修改（双审第一步）：只生成待复核变更单，当前版本继续生效 */
    public function saveRules(Request $request): JsonResponse
    {
        $in = $request->validate([
            'rules' => 'required|array|min:1|max:500', 'rules.*.revenue_type' => 'required|string|max:24', 'rules.*.tier_code' => 'required|string|max:24',
            'rules.*.rate_bp' => 'required|integer|min:0|max:10000', 'note' => 'sometimes|nullable|string|max:255', 'base_version' => 'sometimes|nullable|integer|min:0',
        ]);
        $change = $this->rules->submit($in['rules'], $this->op($request), $in['note'] ?? null, isset($in['base_version']) ? (int) $in['base_version'] : null);
        $this->audit->log($request, 'commission.rules.submit', 'commission_rule_change', $change['id'], null,
            ['base_version' => $change['base_version'], 'diff' => $change['diff'], 'note' => $change['note']]);

        return Api::ok($change);
    }

    public function ruleChanges(Request $request): JsonResponse
    {
        return Api::ok(['items' => $this->rules->changes($this->op($request))]);
    }

    /** 复核通过（双审第二步，复核人 ≠ 提交人）：生成新版本 */
    public function approveRuleChange(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['note' => 'sometimes|nullable|string|max:255']);
        $before = $this->rules->present();
        $change = $this->rules->approveChange($id, $this->op($request), $in['note'] ?? null);
        $after = $this->rules->present();
        $this->audit->log($request, 'commission.rules.approve', 'commission_rule_change', $id,
            ['version' => $before['version'], 'rules' => $before['rules']], ['version' => $after['version'], 'rules' => $after['rules'], 'requested_by' => $change['requested_by']]);

        return Api::ok($change + ['rule_set' => $after]);
    }

    public function rejectRuleChange(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['reason' => 'required|string|max:255']);
        $change = $this->rules->rejectChange($id, $this->op($request), $in['reason']);
        $this->audit->log($request, 'commission.rules.reject', 'commission_rule_change', $id, ['status' => 'PENDING'],
            ['status' => $change['status'], 'reason' => $change['reject_reason'], 'requested_by' => $change['requested_by']]);

        return Api::ok($change);
    }

    // ---------------- 明细 ----------------

    public function items(Request $request): JsonResponse
    {
        $in = $request->validate([
            'subject_id' => 'sometimes|nullable|integer|min:1', 'company_id' => 'sometimes|nullable|integer|min:1', 'status' => 'sometimes|nullable|string|max:16',
            'revenue_type' => 'sometimes|nullable|string|max:24', 'item_type' => 'sometimes|nullable|string|max:12', 'order_no' => 'sometimes|nullable|string|max:64',
            'statement_id' => 'sometimes|nullable|integer|min:1', 'from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date',
            'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = DB::table('commission_items');
        foreach (['subject_id', 'company_id', 'status', 'revenue_type', 'item_type', 'order_no', 'statement_id'] as $f) {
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
        [$page, $size] = $this->paging($in);
        $total = (clone $q)->count();
        $sum = (int) (clone $q)->sum('amount_cents');

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($i) => CommissionService::presentItem($i))->all(),
            'total' => $total, 'sum_cents' => $sum, 'page' => $page, 'page_size' => $size]);
    }

    public function sources(Request $request): JsonResponse
    {
        $in = $request->validate([
            'status' => 'sometimes|nullable|string|max:12', 'company_id' => 'sometimes|nullable|integer|min:1', 'order_no' => 'sometimes|nullable|string|max:64',
            'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = DB::table('commission_sources');
        foreach (['status', 'company_id', 'order_no'] as $f) {
            if (! empty($in[$f])) {
                $q->where($f, $in[$f]);
            }
        }
        [$page, $size] = $this->paging($in);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($s) => CommissionService::presentSource($s))->all(),
            'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function retrySource(Request $request, int $id): JsonResponse
    {
        if (! $this->commission->retry($id)) {
            throw BillingException::conflict('STATE_CONFLICT', '只有失败 / 待处理的来源能重试');
        }
        $r = $this->commission->processOne($id);
        $this->audit->log($request, 'commission.source.retry', 'commission_source', $id, null, ['result' => $r]);

        return Api::ok(['result' => $r, 'source' => CommissionService::presentSource(DB::table('commission_sources')->where('id', $id)->first())]);
    }

    public function summary(): JsonResponse
    {
        $by = fn (string $col) => DB::table('commission_items')->select($col, DB::raw('COUNT(*) as n'), DB::raw('SUM(amount_cents) as s'))->groupBy($col)->get()
            ->mapWithKeys(fn ($r) => [$r->{$col} => ['count' => (int) $r->n, 'amount_cents' => (int) $r->s]])->all();

        return Api::ok([
            'by_status' => $by('status'), 'by_revenue_type' => $by('revenue_type'),
            'sources' => DB::table('commission_sources')->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status')->map(fn ($v) => (int) $v)->all(),
            'statements_pending' => DB::table('commission_statements')->whereIn('status', ['GENERATED', 'FIRST_APPROVED'])->count(),
            'credited_cents' => (int) DB::table('commission_statements')->where('status', 'CREDITED')->sum('payable_cents'),
            'debt_cents' => (int) DB::table('commission_debts')->where('status', 'OPEN')->sum('remaining_cents'),
            'enabled' => CommissionService::enabled(),
        ]);
    }

    // ---------------- 账单 ----------------

    public function statements(Request $request): JsonResponse
    {
        $in = $request->validate([
            'status' => 'sometimes|nullable|string|max:16', 'subject_id' => 'sometimes|nullable|integer|min:1', 'period' => 'sometimes|nullable|string|max:7',
            'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = DB::table('commission_statements');
        foreach (['status', 'subject_id', 'period'] as $f) {
            if (! empty($in[$f])) {
                $q->where($f, $in[$f]);
            }
        }
        [$page, $size] = $this->paging($in);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($s) => $this->statements->present($s))->all(),
            'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function statement(int $id): JsonResponse
    {
        $s = DB::table('commission_statements')->where('id', $id)->first() ?? throw BillingException::notFound('账单不存在');

        return Api::ok($this->statements->present($s, true));
    }

    public function generate(Request $request): JsonResponse
    {
        $in = $request->validate(['period' => 'sometimes|nullable|string|size:7', 'subject_id' => 'sometimes|nullable|integer|min:1', 'dry_run' => 'sometimes|boolean']);
        $period = $in['period'] ?? CommissionStatementService::lastPeriod();
        $dry = (bool) ($in['dry_run'] ?? false);
        if (! $dry) {
            $this->commission->processPending(500);
            $this->commission->sweepDue();
        }
        $r = $this->statements->generate($period, isset($in['subject_id']) ? (int) $in['subject_id'] : null, $dry);
        if (! $dry) {
            $this->audit->log($request, 'commission.statements.generate', 'commission_period', $period, null, ['generated' => $r['generated'], 'skipped' => $r['skipped']]);
        }

        return Api::ok($r);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['note' => 'sometimes|nullable|string|max:255']);
        $before = DB::table('commission_statements')->where('id', $id)->first() ?? throw BillingException::notFound('账单不存在');
        $r = $this->statements->approve($id, $this->op($request), $in['note'] ?? null);
        $this->audit->log($request, $r['status'] === 'CREDITED' ? 'commission.statement.credit' : 'commission.statement.first_approve', 'commission_statement', $id,
            ['status' => $before->status], ['status' => $r['status'], 'payable_cents' => $r['payable_cents'], 'txn_no' => $r['txn_no']]);

        return Api::ok($r);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $in = $request->validate(['reason' => 'required|string|max:255']);
        $before = DB::table('commission_statements')->where('id', $id)->first() ?? throw BillingException::notFound('账单不存在');
        $r = $this->statements->reject($id, $this->op($request), $in['reason']);
        $this->audit->log($request, 'commission.statement.reject', 'commission_statement', $id, ['status' => $before->status], ['status' => $r['status'], 'reason' => $in['reason']]);

        return Api::ok($r);
    }

    public function debts(Request $request): JsonResponse
    {
        $in = $request->validate(['subject_id' => 'sometimes|nullable|integer|min:1', 'status' => 'sometimes|nullable|string|max:12']);
        $q = DB::table('commission_debts');
        foreach (['subject_id', 'status'] as $f) {
            if (! empty($in[$f])) {
                $q->where($f, $in[$f]);
            }
        }

        return Api::ok(['items' => $q->orderByDesc('id')->limit(200)->get()->map(fn ($d) => [
            'id' => (int) $d->id, 'subject_id' => (int) $d->subject_id, 'amount_cents' => (int) $d->amount_cents, 'remaining_cents' => (int) $d->remaining_cents,
            'origin_statement_id' => $d->origin_statement_id !== null ? (int) $d->origin_statement_id : null, 'status' => $d->status,
            'created_at' => $d->created_at ? \Illuminate\Support\Carbon::parse($d->created_at)->toIso8601String() : null,
        ])->all()]);
    }
}
