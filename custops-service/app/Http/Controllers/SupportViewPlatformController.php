<?php

namespace App\Http\Controllers;

use App\Support\Api;
use App\Support\CustopsException;
use App\SupportView\SupportViewAudit;
use App\SupportView\SupportViewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Y3 代查看·平台端（路径相对 /api/v1/platform/support-view；先过 custops.admin = 网关口令 + 平台管理员，再过 support.gate:platform）。
 *   GET  /grants?company_id=                     某企业的授权（生效与最近）
 *   POST /requests                               发起 {company_id, grant_id, reason, minutes}            要 2FA
 *   GET  /requests/changes?status=&limit=        X4 同形列表（createReviewApi('/api/v1/platform/support-view/requests')）
 *   POST /requests/changes/{id}/approve          复核通过（另一位员工）                                    要 2FA
 *   POST /requests/changes/{id}/reject           拒绝（必须写原因）
 *   POST /requests/changes/{id}/withdraw         撤回（申请人）
 *   POST /requests/{id}/enter                    申请人进入 → 一次性进入码（60 秒）                         要 2FA
 *   POST /sessions/{id}/reenter                  刷新恢复 → 新进入码（本人、会话进行中）
 *   POST /exchange {code}                        进入码换只读 token（本人；换一次轮换一次）
 *   POST /sessions/{id}/end                      结束会话（本人或任一平台管理员）
 *   GET  /sessions?scope=mine|live|all           会话列表
 * 2FA（F4）：网关校验员工的 TOTP 凭证后带 X-Ops-2fa-User（= X-User-Id）和 X-Ops-2fa-At（unix 秒）；这里再核人和 5 分钟时效。
 * 职责分离（F2）：网关带 X-Ops-Staff-Id（Y1 ops.perm 解析到的员工）时按员工 id 判「不能复核自己」，否则按 user_id / jdy-ops-client 映射。
 */
class SupportViewPlatformController extends Controller
{
    public function __construct(private readonly SupportViewService $svc)
    {
    }

    public function grants(Request $request): JsonResponse
    {
        $cid = (int) $request->query('company_id', 0);
        if ($cid <= 0) {
            throw new CustopsException('VALIDATION_FAILED', '请指定企业', 422);
        }

        return Api::ok(['items' => $this->svc->grantsForCompany($cid)]);
    }

    public function submit(Request $request): JsonResponse
    {
        $this->requireTwoFactor($request);
        $v = Validator::make($request->all(), [
            'company_id' => 'required|integer|min:1',
            'grant_id' => 'required|integer|min:1',
            'reason' => 'required|string|max:500',
            'minutes' => 'required|integer',
        ])->validate();
        $change = $this->svc->submit($this->uid($request), $this->uname($request), (int) $v['company_id'], (int) $v['grant_id'], (string) $v['reason'], (int) $v['minutes'], $this->opsStaff($request));
        SupportViewAudit::record($request, 'platform', 'request_submit', 3, [
            'company_id' => (int) $v['company_id'], 'target_type' => 'support_request', 'target_id' => (string) $change['id'],
            'reason' => mb_substr((string) $v['reason'], 0, 200), 'approval_id' => (string) $change['id'],
        ]);

        return Api::ok($change, 'ok', 201);
    }

    public function listChanges(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'all');
        $status = in_array($status, ['pending', 'history', 'all'], true) ? $status : 'all';
        $cid = (int) $request->query('subject_id', $request->query('company_id', 0));

        return Api::ok($this->svc->listChanges($this->uid($request), $status, (int) $request->query('limit', 50), $cid > 0 ? $cid : null));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->requireTwoFactor($request);
        $note = $request->input('note');
        $change = $this->svc->approve($id, $this->uid($request), $this->uname($request), is_string($note) ? $note : null, $this->opsStaff($request));
        SupportViewAudit::record($request, 'platform', 'request_approve', 3, [
            'company_id' => (int) $change['meta']['company_id'], 'target_type' => 'support_request', 'target_id' => (string) $id, 'approval_id' => (string) $id,
        ]);

        return Api::ok($change);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $reason = $request->input('reason');
        $change = $this->svc->reject($id, $this->uid($request), $this->uname($request), is_string($reason) ? $reason : '', $this->opsStaff($request));
        SupportViewAudit::record($request, 'platform', 'request_reject', 2, [
            'company_id' => (int) $change['meta']['company_id'], 'target_type' => 'support_request', 'target_id' => (string) $id,
            'reason' => mb_substr((string) $reason, 0, 200), 'approval_id' => (string) $id,
        ]);

        return Api::ok($change);
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $reason = $request->input('reason');
        $change = $this->svc->withdraw($id, $this->uid($request), is_string($reason) ? $reason : null);
        SupportViewAudit::record($request, 'platform', 'request_withdraw', 1, [
            'company_id' => (int) $change['meta']['company_id'], 'target_type' => 'support_request', 'target_id' => (string) $id, 'approval_id' => (string) $id,
        ]);

        return Api::ok($change);
    }

    public function enter(Request $request, int $id): JsonResponse
    {
        $this->requireTwoFactor($request);
        $out = $this->svc->enter($id, $this->uid($request), $this->uname($request), $request->ip());
        SupportViewAudit::record($request, 'platform', 'session_enter', 3, [
            'company_id' => (int) $out['session']['company_id'], 'target_type' => 'support_session',
            'target_id' => (string) $out['session']['session_id'], 'approval_id' => (string) $id,
            'acting_as' => (string) $out['session']['acting_user_id'],
        ]);

        return Api::ok($out);
    }

    public function reenter(Request $request, int $id): JsonResponse
    {
        $out = $this->svc->reenter($id, $this->uid($request));
        SupportViewAudit::record($request, 'platform', 'session_reenter', 2, [
            'company_id' => (int) $out['session']['company_id'], 'target_type' => 'support_session', 'target_id' => (string) $id,
        ]);

        return Api::ok($out);
    }

    public function exchange(Request $request): JsonResponse
    {
        $code = $request->input('code');
        $out = $this->svc->exchange(is_string($code) ? $code : '', $this->uid($request));
        SupportViewAudit::record($request, 'platform', 'token_exchange', 2, [
            'company_id' => (int) $out['session']['company_id'], 'target_type' => 'support_session',
            'target_id' => (string) $out['session']['session_id'], 'acting_as' => (string) $out['session']['acting_user_id'],
        ]);

        return Api::ok($out);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        $out = $this->svc->endSession($id, 'ended_by_staff');
        SupportViewAudit::record($request, 'platform', 'session_end', 2, [
            'company_id' => (int) $out['company_id'], 'target_type' => 'support_session', 'target_id' => (string) $id,
        ]);

        return Api::ok($out);
    }

    public function sessions(Request $request): JsonResponse
    {
        $scope = (string) $request->query('scope', 'mine');

        return Api::ok(['items' => match ($scope) {
            'live' => $this->svc->sessions(null, true),
            'all' => $this->svc->sessions(null, false, (int) $request->query('limit', 50)),
            default => $this->svc->sessions($this->uid($request), false, (int) $request->query('limit', 50)),
        }]);
    }

    /** F4：网关已校验 2FA 才会带这两个头；这里再核是不是本人、是不是 5 分钟内 */
    private function requireTwoFactor(Request $request): void
    {
        $who = (int) $request->headers->get('X-Ops-2fa-User', 0);
        $at = (int) $request->headers->get('X-Ops-2fa-At', 0);
        $window = (int) config('custops_support.two_factor_window', 300);
        if ($who <= 0 || $who !== $this->uid($request) || $at <= 0 || abs(time() - $at) > $window) {
            throw new CustopsException('TWO_FACTOR_REQUIRED', '代查看是敏感操作，请先完成二次验证（5 分钟内有效）', 403);
        }
    }

    /** Y1 ops.perm 解析到的员工 id（网关 X-Ops-Staff-Id；off 模式 / 未上线时没有） */
    private function opsStaff(Request $request): ?int
    {
        $v = (string) $request->headers->get('X-Ops-Staff-Id', '');

        return ctype_digit($v) && (int) $v > 0 ? (int) $v : null;
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }

    private function uname(Request $request): ?string
    {
        $n = rawurldecode((string) $request->headers->get('X-User-Name', ''));

        return $n !== '' ? mb_substr($n, 0, 64) : null;
    }
}
