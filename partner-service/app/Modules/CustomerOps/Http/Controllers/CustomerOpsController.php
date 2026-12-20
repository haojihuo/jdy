<?php

namespace App\Modules\CustomerOps\Http\Controllers;

use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Support\Status;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Y2 客户运维动作的 partner 侧最小内部接口（routes/modules/customer_ops.php）。只被 custops-service 在运维单「复核通过」后调用；
 * 发起 / 复核 / 2FA / 双人都在 custops 做完了，这里只执行「撤销服务商授权」= 平台终止委托单（复用 DelegationService，权限回收、通知伙伴、事件都照旧）。
 */
class CustomerOpsController
{
    public function __construct(private readonly DelegationService $svc)
    {
    }

    public function delegations(int $cid): JsonResponse
    {
        $items = DB::table('dlg_delegations')->where('customer_company_id', $cid)
            ->whereNotIn('status', array_merge(Status::FINAL, [Status::DRAFT]))
            ->orderByDesc('id')->limit(100)
            ->get(['id', 'no', 'status', 'partner_subject_id', 'partner_company_id', 'partner_name', 'types', 'deliver_by', 'access_expires_at'])
            ->map(fn ($d) => [
                'id' => (int) $d->id, 'no' => (string) $d->no, 'status' => (string) $d->status,
                'partner_subject_id' => (int) $d->partner_subject_id, 'partner_company_id' => (int) $d->partner_company_id, 'partner_name' => $d->partner_name,
                'types' => array_values((array) (json_decode((string) $d->types, true) ?: [])),
                'deliver_by' => DelegationService::iso($d->deliver_by), 'access_expires_at' => DelegationService::iso($d->access_expires_at),
                'terminable' => in_array((string) $d->status, Status::PLATFORM_TERMINABLE, true),
            ])->all();

        return Api::ok(['items' => $items, 'total' => count($items)]);
    }

    public function terminate(Request $r, int $id): JsonResponse
    {
        $in = $r->validate([
            'company_id' => 'required|integer|min:1',
            'reason' => 'required|string|max:500',
            'operator_user_id' => 'sometimes|nullable|integer|min:0',
            'ops_request_id' => 'sometimes|nullable|integer|min:1',
        ]);
        $d = DB::table('dlg_delegations')->where('id', $id)->first();
        if ($d === null || (int) $d->customer_company_id !== (int) $in['company_id']) {
            throw new PartnerException('NOT_FOUND', '这家企业没有这张委托单', 404);
        }
        $out = static fn (object $row, bool $already) => Api::ok(['id' => (int) $row->id, 'no' => (string) $row->no, 'status' => (string) $row->status,
            'delegation_status' => (string) $row->status, 'already' => $already]);
        if (in_array((string) $d->status, Status::FINAL, true)) {
            // 已经结束（含上次「结果未知」其实已执行）：授权早已收回，幂等成功
            return $out($d, true);
        }
        if ((string) $d->status === Status::PUBLISHING) {
            throw new PartnerException('OPS_DELEGATION_PUBLISHING', '委托单正在发布中，不能直接终止；请到「委托管理」走发布中强制终止（双人）', 409);
        }
        $reason = mb_substr('平台运维单'.(isset($in['ops_request_id']) ? ' #'.$in['ops_request_id'] : '').'：'.trim((string) $in['reason']), 0, 255);
        $uid = (int) ($in['operator_user_id'] ?? 0);
        if ((string) $d->status === Status::PENDING_ACCEPT) {
            $d = $this->svc->transition($d, Status::TERMINATED, 'platform', $uid,
                ['terminated_at' => now(), 'terminated_by' => 'PLATFORM', 'terminated_reason' => $reason], 'terminated', ['reason' => $reason], true);
            $this->svc->finalize($d);
        } else {
            $this->svc->terminate($d, 'platform', $uid, $reason, true);
        }
        Log::info('partner.customer_ops.terminated', ['delegation_id' => $id, 'company_id' => (int) $in['company_id'], 'ops_request_id' => $in['ops_request_id'] ?? null]);

        return $out($this->svc->find($id), false);
    }
}
