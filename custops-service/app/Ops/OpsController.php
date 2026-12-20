<?php

namespace App\Ops;

use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\CustopsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * 客户运维动作（Y2）。路径相对 /api/v1/platform/customer-center/ops-requests（网关 ANY customer-center/* → custops.admin；
 * 网关 ops.perm 按 Y1-权限点.md §4.3 预登记的路径判点，这里按同样的点再判一次）：
 *   GET  /actions                                动作字典（权限点、级别、是否 2FA / 原因 / 双审 / 通知客户）+ 我的员工身份摘要
 *   GET  /customers/{id}/context                 运维页签：动作、现状、可选版本 / 资源包 / 计量项、进行中的服务商委托
 *   POST /{action}                               发起 {company_id, params, reason, verify_token?} → ReviewChange（201）；action ∈ OpsActions::DEFS
 *   以下按 X4-双审组件.md §1 同形（前端 createReviewApi('/api/v1/platform/customer-center/ops-requests')）：
 *   GET  /changes?status=&limit=&company_id=（或 subject_id=，同义）
 *   POST /changes/{rid}/approve   {note?, verify_token?}  复核通过 → 立即执行 → 返回带执行结果的 ReviewChange
 *   POST /changes/{rid}/reject    {reason}
 *   POST /changes/{rid}/withdraw  {reason?}
 *   POST /changes/{rid}/retry     {verify_token?}         结果未知时重试执行（同一幂等键）
 * 审计（jdy-log-client，side=platform、company_id=该企业）：流程事件 customer_ops.submit|approve|reject|withdraw|retry 记 L0
 * （平台内部流程，企业端「平台操作记录」不显示）；真正执行的动作 customer_ops.<action> 按动作级别记（L3，企业端可见）。
 */
class OpsController extends Controller
{
    public function __construct(
        private readonly OpsRequestService $svc,
        private readonly OpsIdentity $identity,
        private readonly OpsDownstream $down,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(Request $request): JsonResponse
    {
        $this->identity->authorize($request, OpsActions::VIEW_PERM);

        return Api::ok(['enabled' => (bool) config('custops_ops.enabled', true), 'actions' => OpsActions::catalog(), 'me' => $this->me($request)]);
    }

    public function context(Request $request, int $id): JsonResponse
    {
        $this->identity->authorize($request, OpsActions::VIEW_PERM);
        $snap = $this->svc->assertCustomer($id);
        $state = $this->down->call('billing', 'GET', '/'.$id.'/state', [], null, null, 3);
        $catalog = $this->down->call('billing', 'GET', '/catalog', [], null, null, 3);
        $dlg = $this->down->call('partner', 'GET', '/companies/'.$id.'/delegations', [], null, null, 3);
        $part = static fn (array $r) => $r['ok'] ? ['status' => 'ok', 'data' => $r['data']]
            : ['status' => $r['code'] === 'OPS_DOWNSTREAM_NOT_CONFIGURED' ? 'not_configured' : 'error', 'data' => null, 'message' => $r['message']];

        return Api::ok([
            'enabled' => (bool) config('custops_ops.enabled', true),
            'company' => ['id' => $id, 'name' => $snap->name, 'company_status' => $snap->company_status, 'edition_code' => $snap->edition_code,
                'expires_at' => \App\Support\Times::iso($snap->expires_at), 'sub_status' => $snap->sub_status],
            'actions' => OpsActions::catalog(),
            'me' => $this->me($request),
            'billing_state' => $part($state),
            'billing_catalog' => $part($catalog),
            'delegations' => $part($dlg),
            'notify_configured' => app(OpsNotifier::class)->configured(),
            'pending_count' => \Illuminate\Support\Facades\DB::table('cs_ops_requests')->where('company_id', $id)->where('status', 'pending')->count(),
        ]);
    }

    public function submit(Request $request, string $action): JsonResponse
    {
        $this->enabled();
        $def = OpsActions::def($action);
        $v = Validator::make($request->all(), [
            'company_id' => 'required|integer|min:1',
            'params' => 'nullable|array',
            'reason' => 'required|string|min:4|max:500',
            'verify_token' => 'nullable|string|max:512',
        ])->validate();
        $id = (int) $v['company_id'];
        $this->identity->authorize($request, $def['perm']);
        $who = $this->identity->resolve($request);
        $gap = (int) config('custops_ops.submit_throttle', 3);
        if ($gap > 0 && ! Cache::add('cs:ops-submit:'.$who['user_id'], 1, $gap)) {
            throw new CustopsException('HTTP_429', '操作太频繁，请稍后再试', 429);
        }
        try {
            $params = OpsActions::normalize($action, (array) ($v['params'] ?? []));
            $level = OpsActions::level($action, $params);
            $twoFa = $level === 'L3' ? $this->identity->verify2fa($request) : false;
            $c = $this->svc->submit($id, $action, $params, trim((string) $v['reason']), $who, $twoFa);
        } catch (CustopsException $e) {
            $this->audit->record($request, 'customer_ops.submit', 'L0', $id, 'ops_request', null, 'fail', $e->errorCode, ['action' => $action]);
            throw $e;
        }
        $this->audit->record($request, 'customer_ops.submit', 'L0', $id, 'ops_request', (string) $c['id'], 'success', null, [
            'action' => $action, 'action_level' => $c['meta']['level'], 'params' => $c['meta']['params'], 'staff_id' => $who['staff_id'], '2fa' => $c['meta']['submit_2fa'],
            'reason' => mb_substr(trim((string) $v['reason']), 0, 200),
        ]);

        return Api::ok($c, 'ok', 201);
    }

    public function list(Request $request): JsonResponse
    {
        $this->identity->authorize($request, OpsActions::VIEW_PERM);
        $v = Validator::make($request->query(), ['status' => 'nullable|in:pending,history,all', 'limit' => 'nullable|integer|min:1|max:200',
            'company_id' => 'nullable|integer|min:1', 'subject_id' => 'nullable|integer|min:1'])->validate();
        // subject_id = X4 双审组件 AdminReviewPanel 的 subjectId（这里就是企业号）
        $cid = isset($v['company_id']) ? (int) $v['company_id'] : (isset($v['subject_id']) ? (int) $v['subject_id'] : null);

        return Api::ok($this->svc->list($cid, $this->identity->resolve($request), (string) ($v['status'] ?? 'all'), (int) ($v['limit'] ?? 50)));
    }

    public function approve(Request $request, int $rid): JsonResponse
    {
        $this->enabled();
        $v = Validator::make($request->all(), ['note' => 'nullable|string|max:500', 'verify_token' => 'nullable|string|max:512'])->validate();
        $id = $this->companyOf($rid);

        return $this->run($request, $id, $rid, 'approve', function (array $who, bool $twoFa) use ($request, $id, $rid, $v) {
            return $this->svc->approve($id, $rid, trim((string) ($v['note'] ?? '')), $who, $twoFa, AuditLogger::requestId($request));
        });
    }

    public function retry(Request $request, int $rid): JsonResponse
    {
        $this->enabled();
        Validator::make($request->all(), ['verify_token' => 'nullable|string|max:512'])->validate();
        $id = $this->companyOf($rid);

        return $this->run($request, $id, $rid, 'retry', fn (array $who) => $this->svc->retry($id, $rid, $who, AuditLogger::requestId($request)));
    }

    public function reject(Request $request, int $rid): JsonResponse
    {
        $this->enabled();
        $id = $this->companyOf($rid);
        $v = Validator::make($request->all(), ['reason' => 'nullable|string|max:500', 'note' => 'nullable|string|max:500'])->validate();
        $this->identity->authorize($request, OpsActions::APPROVE_PERM);
        $who = $this->identity->resolve($request);

        return $this->simple($request, $id, $rid, 'reject', fn () => $this->svc->reject($id, $rid, trim((string) ($v['reason'] ?? $v['note'] ?? '')), $who));
    }

    public function withdraw(Request $request, int $rid): JsonResponse
    {
        $this->enabled();
        $id = $this->companyOf($rid);
        $v = Validator::make($request->all(), ['reason' => 'nullable|string|max:500'])->validate();
        $who = $this->identity->resolve($request);

        return $this->simple($request, $id, $rid, 'withdraw', fn () => $this->svc->withdraw($id, $rid, trim((string) ($v['reason'] ?? '')), $who));
    }

    /** 运维单属于哪家企业（审单路径里没有企业号；不存在 404 CHANGE_NOT_FOUND） */
    private function companyOf(int $rid): int
    {
        return (int) $this->svc->row(null, $rid)->company_id;
    }

    /** 复核通过 / 重试：权限点 ops:customer:ops-request:approve（Y1：复核并执行）；L3 要二次验证；执行结果单独按动作级别记审计 */
    private function run(Request $request, int $id, int $rid, string $step, callable $fn): JsonResponse
    {
        try {
            $row = $this->svc->row($id, $rid);
            $this->identity->authorize($request, OpsActions::APPROVE_PERM);
            $who = $this->identity->resolve($request);
            $twoFa = $row->level === 'L3' ? $this->identity->verify2fa($request) : false;
            [$out, $after] = $fn($who, $twoFa);
        } catch (CustopsException $e) {
            $this->audit->record($request, 'customer_ops.'.$step, 'L0', $id, 'ops_request', (string) $rid, 'fail', $e->errorCode);
            throw $e;
        }
        $this->audit->record($request, 'customer_ops.'.$step, 'L0', $id, 'ops_request', (string) $rid, 'success', null,
            ['action' => $after->action, 'staff_id' => $who['staff_id'], '2fa' => $twoFa]);
        $this->audit->record($request, 'customer_ops.'.$after->action, (string) $after->level, $id, 'ops_request', (string) $rid,
            $after->status === 'succeeded' ? 'success' : 'fail', $after->status === 'succeeded' ? null : (string) $after->error_code, [
                'summary' => OpsActions::describe((string) $after->action, (array) json_decode((string) $after->params, true)),
                'params' => json_decode((string) $after->params, true),
                'before' => json_decode((string) ($after->before ?? 'null'), true),
                'result' => json_decode((string) ($after->result ?? 'null'), true),
                'submitted_by' => (int) $after->submitted_by_user, 'submitted_by_staff' => $after->submitted_by_staff === null ? null : (int) $after->submitted_by_staff,
                'reviewed_by' => (int) $after->reviewed_by_user, 'reviewed_by_staff' => $after->reviewed_by_staff === null ? null : (int) $after->reviewed_by_staff,
                'outcome_unknown' => (bool) $after->outcome_unknown, 'reason' => mb_substr((string) $after->reason, 0, 200),
            ]);

        return Api::ok($out);
    }

    private function simple(Request $request, int $id, int $rid, string $step, callable $fn): JsonResponse
    {
        try {
            $out = $fn();
        } catch (CustopsException $e) {
            $this->audit->record($request, 'customer_ops.'.$step, 'L0', $id, 'ops_request', (string) $rid, 'fail', $e->errorCode);
            throw $e;
        }
        $this->audit->record($request, 'customer_ops.'.$step, 'L0', $id, 'ops_request', (string) $rid, 'success', null, ['action' => $out['meta']['action']]);

        return Api::ok($out);
    }

    private function enabled(): void
    {
        if (! (bool) config('custops_ops.enabled', true)) {
            throw new CustopsException('OPS_DISABLED', '客户运维动作未开启', 404);
        }
    }

    private function me(Request $request): array
    {
        $id = $this->identity->resolve($request);

        return ['user_id' => $id['user_id'], 'staff_id' => $id['staff_id'], 'identity_source' => $id['source'], 'rbac' => (string) config('custops_ops.rbac', 'shadow'),
            'require_2fa' => (bool) config('custops_ops.require_2fa', true), 'two_fa_available' => $this->identity->configured()];
    }
}
