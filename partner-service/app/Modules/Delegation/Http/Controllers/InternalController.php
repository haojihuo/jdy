<?php

namespace App\Modules\Delegation\Http\Controllers;

use App\Modules\Delegation\Services\AuditLogs;
use App\Modules\Delegation\Services\DataChanges;
use App\Modules\Delegation\Services\DelegateContext;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Services\DesignLocks;
use App\Modules\Delegation\Support\Status;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 内部接口 /api/v1/internal/partner/**（只挂 internal.token；网关不对外转发 /api/v1/internal/**）。
 * 调用方：网关（delegate-context、design-locks、audit/ingest、data-changes）、billing（delegate-context）、users-service（delegation-sessions）。
 */
class InternalController
{
    public function context(Request $r, DelegateContext $ctx): JsonResponse
    {
        $did = (int) $r->query('delegation_id', 0);
        $uid = (int) $r->query('user_id', 0);
        $cid = (int) $r->query('company_id', 0);
        if ($did <= 0 || $uid <= 0 || $cid <= 0) {
            // 参数不全按无效（不是 4xx），调用方据此拒绝
            return Api::ok(['valid' => false, 'reason' => 'bad_request']);
        }

        return Api::ok($ctx->resolve($did, $uid, $cid));
    }

    public function designLocks(Request $r, DesignLocks $locks): JsonResponse
    {
        $cid = (int) $r->query('company_id', 0);
        if ($cid <= 0 || ! (bool) config('partner.delegation_enabled', false)) {
            return Api::ok(['locks' => []]);
        }

        return Api::ok(['locks' => $locks->activeFor($cid)]);
    }

    public function ingest(Request $r, AuditLogs $logs, DelegationService $svc): JsonResponse
    {
        $items = (array) $r->input('items', []);
        $res = $logs->ingest($items);
        // 兜底推进「首次进入」：users-service 的会话上报可能丢
        $seen = [];
        foreach (array_slice($items, 0, 1000) as $it) {
            $did = (int) ($it['delegation_id'] ?? 0);
            $uid = (int) ($it['real_user_id'] ?? 0);
            if ($did > 0 && $uid > 0 && ! isset($seen[$did.':'.$uid])) {
                $seen[$did.':'.$uid] = true;
                $d = DB::table('dlg_delegations')->where('id', $did)->first();
                if ($d !== null && in_array((string) $d->status, [Status::READY, Status::REJECTED, Status::ROLLED_BACK], true)
                    && in_array((int) ($it['company_id'] ?? 0), array_filter([(int) $d->customer_company_id, (int) $d->sandbox_company_id]), true)) {
                    $svc->markEntered($d, $uid);
                }
            }
        }

        return Api::ok($res);
    }

    /** 网关在委托写请求转发前登记前镜像：委托单必须在干活区间、企业必须是客户企业、写的人必须在册 */
    public function recordChange(Request $r, DataChanges $changes): JsonResponse
    {
        $d = DB::table('dlg_delegations')->where('id', (int) $r->input('delegation_id', 0))->first();
        if ($d === null) {
            throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
        }
        if ((int) $r->input('company_id', 0) !== (int) $d->customer_company_id) {
            throw new PartnerException('DELEGATION_COMPANY_MISMATCH', '企业与委托单不符', 403);
        }
        if (! in_array((string) $d->status, Status::PARTNER_WORKING, true)) {
            throw PartnerException::stateConflict((string) $d->status, Status::PARTNER_WORKING);
        }
        if (! DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('user_id', (int) $r->input('user_id', 0))->where('status', 'active')->exists()) {
            throw PartnerException::staffForbidden('不是该委托的在册人员');
        }

        return Api::ok(['id' => $changes->record($d, $r->all())]);
    }

    public function finishChange(Request $r, int $id, DataChanges $changes): JsonResponse
    {
        if (! DB::table('dlg_data_changes')->where('id', $id)->exists()) {
            throw new PartnerException('NOT_FOUND', '账本记录不存在', 404);
        }
        $changes->finish($id, $r->all());

        return Api::ok(['id' => $id]);
    }

    /**
     * forms-service 回滚口兑换票据（X2）。票据只在企业发起的回滚里生成，内部口令本身换不出参数；
     * 无效 / 用过 / 过期 / 动作不符一律 403，forms 据此拒绝回滚。
     */
    public function redeemRollbackTicket(Request $r): JsonResponse
    {
        $payload = DataChanges::redeemTicket((string) $r->input('ticket', ''), (string) $r->input('action', ''));
        if ($payload === null) {
            throw new PartnerException('ROLLBACK_TICKET_INVALID', '回滚票据无效、已使用或已过期', 403);
        }

        return Api::ok($payload);
    }

    public function session(Request $r, DelegationService $svc): JsonResponse
    {
        $svc->onSession($r->all());

        return Api::ok(['ok' => true]);
    }
}
