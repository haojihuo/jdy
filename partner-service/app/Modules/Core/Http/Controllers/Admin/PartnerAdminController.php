<?php

namespace App\Modules\Core\Http\Controllers\Admin;

use App\Modules\Core\Http\Controllers\CoreController;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\NewPages;
use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Core\Services\Rules;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 平台端伙伴管理：列表与详情、手动设标记、延期 / 停用 / 恢复 / 指派档位（单人 + 审计）、
 * 强制退出 / 清退 / 解除平台冻结或清退标记（双人审核，DualReview）、审核单、生命周期看板、审计日志、平台待办。
 */
class PartnerAdminController extends CoreController
{
    public function __construct(
        private readonly PartnerDirectory $directory,
        private readonly PartnerLifecycle $lifecycle,
        private readonly DualReview $review,
        private readonly AuditLogger $audit,
    ) {}

    public function subjects(Request $request): JsonResponse
    {
        $q = DB::table('pt_subjects as s')->leftJoin('pt_memberships as m', 'm.subject_id', '=', 's.id')
            ->select('s.*')->distinct();
        if ($request->filled('keyword')) {
            $kw = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->query('keyword')).'%';
            $q->where(fn ($w) => $w->where('s.display_name', 'like', $kw)->orWhere('s.company_id', (int) $request->query('keyword')));
        }
        foreach (['role_type_code' => 'm.role_type_code', 'plan_code' => 'm.plan_code', 'status' => 'm.status'] as $param => $col) {
            if ($request->filled($param)) {
                $q->where($col, (string) $request->query($param));
            }
        }
        if ($request->filled('flag')) {
            $q->where('m.hold_flags', 'like', '%"'.preg_replace('/[^A-Z_]/', '', (string) $request->query('flag')).'"%');
        }
        if ($request->filled('expires_from')) {
            $q->where('m.expires_at', '>=', (string) $request->query('expires_from'));
        }
        if ($request->filled('expires_to')) {
            $q->where('m.expires_at', '<=', (string) $request->query('expires_to'));
        }
        if ($request->filled('subject_status')) {
            $q->where('s.status', (string) $request->query('subject_status'));
        }
        $per = max(1, min(100, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $q)->count('s.id');
        $rows = $q->orderByDesc('s.id')->forPage($page, $per)->get();

        return Api::ok([
            'total' => $total, 'page' => $page, 'per_page' => $per,
            'items' => $rows->map(fn ($s) => $this->directory->subject((int) $s->id) + ['memberships' => $this->directory->memberships((int) $s->id)]),
        ]);
    }

    public function subjectDetail(int $id): JsonResponse
    {
        $s = $this->directory->subject($id) ?? throw PartnerException::notFound('主体不存在');
        $mids = DB::table('pt_memberships')->where('subject_id', $id)->pluck('id');
        $wallets = null;
        if ($s['company_id'] !== null) {
            try {
                $wallets = array_values(app(BillingClient::class)->typedWallets((int) $s['company_id']));
            } catch (Throwable) {
                $wallets = null;
            }
        }

        return Api::ok([
            'subject' => $s,
            'memberships' => $this->directory->memberships($id),
            'timeline' => DB::table('pt_membership_events')->whereIn('membership_id', $mids)->orderByDesc('id')->limit(200)->get(),
            'periods' => DB::table('pt_membership_periods')->whereIn('membership_id', $mids)->orderByDesc('id')->get(),
            'changes' => DB::table('pt_plan_changes')->whereIn('membership_id', $mids)->orderByDesc('id')->get(),
            'gifts' => DB::table('pt_gift_grants')->where('subject_id', $id)->orderBy('id')->get(),
            'obligations' => DB::table('pt_exit_obligations')->whereIn('membership_id', $mids)->orderBy('id')->get(),
            'settlements' => DB::table('pt_exit_settlements')->whereIn('membership_id', $mids)->orderBy('membership_id')->orderBy('seq')->get(),
            'staff' => $s['company_id'] !== null ? DB::table('pt_company_staff')->where('company_id', $s['company_id'])->get() : [],
            'wallets' => $wallets,
            // K 包：违约账单（E 的 bill_no 为主，billing 失败不影响详情）
            'penalties' => app(\App\Modules\Core\Services\PenaltyBillsView::class)->forSubject($id, $s['company_id'] !== null ? (int) $s['company_id'] : null, $wallets !== null)['items'],
            'review_post' => DualReview::postStatus(),
            'admin_requests' => DB::table('pt_admin_requests')->whereIn('target_id', $mids->map(fn ($v) => (string) $v))->where('target_type', 'membership')->orderByDesc('id')->get(),
            'audit' => DB::table('pt_audit_logs')->where(fn ($q) => $q->where(fn ($q2) => $q2->where('target_type', 'membership')->whereIn('target_id', $mids->map(fn ($v) => (string) $v)))->orWhere(fn ($q2) => $q2->where('target_type', 'subject')->where('target_id', (string) $id)))->orderByDesc('id')->limit(100)->get(),
        ]);
    }

    /** 手动设 / 解除限制标记。PLATFORM_FROZEN、EXPELLED 打上和解除都要双人（契约 61 §8：会锁住伙伴全部商品），其余单人 + 审计 */
    public function flag(Request $request, int $id): JsonResponse
    {
        $this->membership($id);
        $data = $request->validate(['flag' => 'required|string|in:'.implode(',', Rules::FLAGS), 'on' => 'required|boolean', 'reason' => 'required|string|max:255']);
        if ($data['on'] && in_array($data['flag'], Rules::DUAL_FLAGS, true) && NewPages::live()) {
            $m = $this->directory->membership($id);
            if (in_array($data['flag'], $m['flags'], true)) {
                return Api::ok($m); // 已经是这个状态，不用再审
            }
            $this->assertLive($m);
            $reqId = $this->review->request($request, 'FLAG_ON', 'membership', (string) $id, ['membership_id' => $id, 'flag' => $data['flag']], $data['reason']);

            return Api::ok(['admin_request_id' => $reqId, 'status' => 'PENDING_REVIEW', 'review' => DualReview::shape($reqId)], 'ok', 202);
        }
        if (! $data['on'] && in_array($data['flag'], Rules::DUAL_FLAGS, true)) {
            $reqId = $this->review->request($request, 'UNFLAG', 'membership', (string) $id, ['membership_id' => $id, 'flag' => $data['flag']], $data['reason']);

            return Api::ok(['admin_request_id' => $reqId, 'status' => 'PENDING_REVIEW', 'review' => DualReview::shape($reqId)], 'ok', 202);
        }
        $before = $this->directory->membership($id)['flags'];
        $this->lifecycle->setFlag($id, $data['flag'], (bool) $data['on'], $data['reason'], $this->uid($request));
        $this->audit->log($request, 'membership.flag', 'membership', $id, $before, $this->directory->membership($id)['flags'], reason: $data['reason']);

        return Api::ok($this->directory->membership($id));
    }

    public function extend(Request $request, int $id): JsonResponse
    {
        $this->membership($id);
        $data = $request->validate(['days' => 'required|integer|min:1|max:3660', 'reason' => 'required|string|max:255']);
        $before = $this->directory->membership($id);
        $this->lifecycle->extend($id, (int) $data['days'], $data['reason'], $this->uid($request));
        $this->audit->log($request, 'membership.extend', 'membership', $id, ['expires_at' => $before['expires_at']], ['expires_at' => $this->directory->membership($id)['expires_at']], reason: $data['reason']);

        return Api::ok($this->directory->membership($id));
    }

    public function deactivate(Request $request, int $id): JsonResponse
    {
        $this->membership($id);
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $m = $this->directory->membership($id);
        if (! NewPages::live()) {
            $this->lifecycle->deactivate($id, $reason, $this->uid($request));
            $this->audit->log($request, 'membership.deactivate', 'membership', $id, ['status' => $m['status']], ['status' => 'DEACTIVATED'], reason: $reason);

            return Api::ok($this->directory->membership($id));
        }
        if ($m['status'] === 'DEACTIVATED') {
            return Api::ok($m);
        }
        $this->assertLive($m);
        $reqId = $this->review->request($request, 'DEACTIVATE', 'membership', (string) $id, ['membership_id' => $id], $reason);

        return Api::ok(['admin_request_id' => $reqId, 'status' => 'PENDING_REVIEW', 'review' => DualReview::shape($reqId)], 'ok', 202);
    }

    private function assertLive(array $m): void
    {
        if (! in_array($m['status'], Rules::DEPOSIT_COUNTED, true)) {
            throw PartnerException::stateConflict((string) $m['status'], Rules::DEPOSIT_COUNTED, '这个伙伴身份已经不在合作中，不需要冻结或停用');
        }
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        $this->membership($id);
        $data = $request->validate(['expires_at' => 'required|date', 'reason' => 'required|string|max:255']);
        $before = $this->directory->membership($id)['status'];
        $this->lifecycle->restore($id, $data['expires_at'], $data['reason'], $this->uid($request));
        $this->audit->log($request, 'membership.restore', 'membership', $id, ['status' => $before], ['status' => 'ACTIVE', 'expires_at' => $data['expires_at']], reason: $data['reason']);

        return Api::ok($this->directory->membership($id));
    }

    /** 指派档位（立即换档，不收差价；用于商务特批，记审计） */
    public function assignPlan(Request $request, int $id): JsonResponse
    {
        $this->membership($id);
        $data = $request->validate(['plan_code' => 'required|string|max:32', 'reason' => 'required|string|max:255', 'when' => 'nullable|string|in:NOW,PERIOD_END']);
        $before = $this->directory->membership($id)['plan_code'];
        $when = $data['when'] ?? 'NOW';
        $this->lifecycle->applyPlanChange($id, $data['plan_code'], $when);
        $this->audit->log($request, 'membership.assign_plan', 'membership', $id, ['plan_code' => $before], ['plan_code' => $data['plan_code'], 'when' => $when], reason: $data['reason']);

        return Api::ok($this->directory->membership($id));
    }

    /** 强制退出 / 清退（expel=true）：提交双人审核单，另一位平台管理员通过后执行 */
    public function forceExit(Request $request, int $id): JsonResponse
    {
        $m = $this->membership($id);
        // X1（R2 P1-2）：reason_type = FORCED（伙伴原因，默认，年费不退）/ PLATFORM（平台原因：下线角色 / 套餐等，年费按天退、保证金不冻结）
        $data = $request->validate(['reason' => 'required|string|max:255', 'expel' => 'sometimes|boolean', 'reason_type' => 'sometimes|nullable|in:FORCED,PLATFORM']);
        if (Rules::isTerminal($m['status'])) {
            throw PartnerException::stateConflict($m['status'], array_keys(array_filter(Rules::TRANSITIONS, fn ($v, $k) => ! Rules::isTerminal($k), ARRAY_FILTER_USE_BOTH)));
        }
        $expel = (bool) ($data['expel'] ?? false);
        $reasonType = $expel ? 'EXPEL' : (string) ($data['reason_type'] ?? 'FORCED');
        $reqId = $this->review->request($request, $expel ? 'EXPEL' : 'FORCE_EXIT', 'membership', (string) $id, ['membership_id' => $id, 'expel' => $expel, 'reason_type' => $reasonType], $data['reason']);

        return Api::ok(['admin_request_id' => $reqId, 'status' => 'PENDING_REVIEW', 'review' => DualReview::shape($reqId)], 'ok', 202);
    }

    /** J 前端的快捷动作：冻结 = 打 PLATFORM_FROZEN；解冻 = 解除（都要双人） */
    public function freeze(Request $request, int $id): JsonResponse
    {
        $request->merge(['flag' => 'PLATFORM_FROZEN', 'on' => true]);

        return $this->flag($request, $id);
    }

    public function unfreeze(Request $request, int $id): JsonResponse
    {
        $request->merge(['flag' => 'PLATFORM_FROZEN', 'on' => false]);

        return $this->flag($request, $id);
    }

    /**
     * 平台报表 GET /admin/reports/{kind}（J 的 6 个标签）→ {kpis[], columns[], rows[]}。
     * A 自己出 funnel（入驻漏斗）与 revenue（伙伴订单收入）；其余由各包在自己的 ServiceProvider 里
     * PartnerAdminController::report('coop', fn (array $range) => [...]) 挂上，没挂时返回空表 + pending=true。
     */
    private static array $reports = [];

    public static function report(string $kind, callable $fn): void
    {
        self::$reports[$kind] = $fn;
    }

    public function reports(Request $request, string $kind): JsonResponse
    {
        $from = (string) $request->query('from', Clock::now()->subDays(30)->format('Y-m-d'));
        $to = (string) $request->query('to', Clock::today());
        $range = ['from' => $from.' 00:00:00', 'to' => $to.' 23:59:59'];
        $fn = self::$reports[$kind] ?? match ($kind) {
            'funnel' => fn (array $r) => $this->funnelReport($r),
            'revenue' => fn (array $r) => $this->revenueReport($r),
            default => null,
        };
        if ($fn === null) {
            return Api::ok(['kpis' => [], 'columns' => [], 'rows' => [], 'pending' => true, 'from' => $from, 'to' => $to]);
        }

        return Api::ok($fn($range) + ['from' => $from, 'to' => $to]);
    }

    private function funnelReport(array $r): array
    {
        $rows = [];
        foreach (DB::table('pt_role_types')->orderBy('sort')->get(['id', 'code', 'name']) as $rt) {
            $base = fn () => DB::table('pt_memberships')->where('role_type_id', $rt->id)->whereBetween('applied_at', [$r['from'], $r['to']]);
            $rows[] = ['label' => $rt->name, 'values' => [
                'applied' => $base()->count(),
                'activated' => $base()->whereNotNull('activated_at')->count(),
                'rejected' => $base()->where('status', 'REJECTED')->count(),
                'withdrawn' => $base()->where('status', 'WITHDRAWN')->count(),
            ]];
        }
        $live = DB::table('pt_memberships')->whereIn('status', ['ACTIVE', 'GRACE'])->count();

        return [
            'kpis' => [['key' => 'applied', 'name' => '新申请', 'value' => array_sum(array_map(fn ($x) => $x['values']['applied'], $rows))], ['key' => 'live', 'name' => '生效中身份', 'value' => $live]],
            'columns' => [['key' => 'applied', 'name' => '申请'], ['key' => 'activated', 'name' => '开通'], ['key' => 'rejected', 'name' => '驳回'], ['key' => 'withdrawn', 'name' => '撤回']],
            'rows' => $rows,
        ];
    }

    private function revenueReport(array $r): array
    {
        $rows = [];
        foreach (DB::table('pt_billing_orders')->where('status', 'PAID')->whereBetween('paid_at', [$r['from'], $r['to']])
            ->selectRaw('type, sub_type, count(*) as n, sum(amount_cents) as cents')->groupBy('type', 'sub_type')->get() as $g) {
            $rows[] = ['label' => trim($g->type.' '.($g->sub_type ?? '')), 'values' => ['orders' => (int) $g->n, 'amount_cents' => (int) $g->cents]];
        }

        return [
            'kpis' => [['key' => 'amount_cents', 'name' => '伙伴订单收入', 'value' => array_sum(array_map(fn ($x) => $x['values']['amount_cents'], $rows)), 'money' => true]],
            'columns' => [['key' => 'orders', 'name' => '订单数'], ['key' => 'amount_cents', 'name' => '金额', 'money' => true]],
            'rows' => $rows,
        ];
    }

    public function adminRequests(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'PENDING');

        return Api::ok(['items' => DB::table('pt_admin_requests')->when($status !== 'ALL', fn ($q) => $q->where('status', $status))->orderByDesc('id')->limit(200)->get()
            ->map(fn ($r) => DualReview::shape($r))->values(),
            // Y：资金审核岗在岗人数（< 2 人时平台端顶部提示，资金类复核会被拒）
            'review_post' => DualReview::postStatus()]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $res = $this->review->approve($request, $id, $request->input('note'));

        return Api::ok($res + ['review' => DualReview::shape($id)]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->review->reject($request, $id, $request->input('note'));

        return Api::ok(['review' => DualReview::shape($id)]);
    }

    /** 生命周期看板（P1 §9.1） */
    public function board(): JsonResponse
    {
        $cols = ['id', 'subject_id', 'company_id', 'role_type_code', 'plan_code', 'status', 'hold_flags', 'expires_at', 'grace_ends_at', 'suspend_ends_at', 'deactivated_at', 'exit_started_at', 'auto_renew'];
        $q = fn () => DB::table('pt_memberships')->orderBy('expires_at')->limit(200);

        return Api::ok([
            'expiring' => $q()->where('status', 'ACTIVE')->where('expires_at', '<=', Clock::now()->addDays(30))->get($cols),
            'grace' => $q()->where('status', 'GRACE')->get($cols),
            'suspended' => $q()->where('status', 'SUSPENDED')->get($cols),
            'deactivated' => $q()->where('status', 'DEACTIVATED')->get($cols),
            'exiting' => $q()->where('status', 'EXITING')->get($cols)->map(fn ($m) => (array) $m + ['open_obligations' => DB::table('pt_exit_obligations')->where('membership_id', $m->id)->where('status', 'OPEN')->count()]),
            'deposit_shortfall' => $q()->whereNotNull('live_key')->where('hold_flags', 'like', '%DEPOSIT_SHORTFALL%')->get($cols),
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $q = DB::table('pt_audit_logs')->orderByDesc('id');
        foreach (['target_type', 'target_id', 'action'] as $k) {
            if ($request->filled($k)) {
                $q->where($k, (string) $request->query($k));
            }
        }

        return Api::ok(['items' => $q->limit(min(500, max(1, (int) $request->query('limit', 100))))->get()]);
    }

    /** 平台待办（company_id = 0） */
    public function todos(): JsonResponse
    {
        return Api::ok(['items' => DB::table('pt_todos')->where('company_id', 0)->where('status', 'OPEN')->orderByDesc('id')->limit(200)->get()]);
    }

    private function membership(int $id): array
    {
        return $this->directory->membership($id) ?? throw PartnerException::notFound('身份不存在');
    }
}
