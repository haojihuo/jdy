<?php

namespace App\Modules\Flow\Listeners;

use App\Modules\Flow\Ports\CorePort;
use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Runtime\PaymentService;
use App\Modules\Flow\Support\FlowException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * B 订阅 A 的进程内事件（契约 §4；A 的 PartnerEvents::on 注册，见 FlowServiceProvider）。
 *
 * A 拥有申请 / 升级 / 退出 / 续费的入口与订单，B 只驱动流程：
 *   membership.applied            → 启动入驻（或加身份）流程；门槛 A 刚经 ApplicationGate 强制算过，这里冻结即可
 *   membership.upgrade_requested  → 启动升级流程（带 change_id；A 不过门槛闸，这里强制重算，不满足则撤销变更单）
 *   membership.exit_applied       → 启动退出流程
 *   membership.renewal_due        → 套餐 / 角色配了续费流程（renew_flow_code）时启动续费流程
 *   membership.withdrawn / rejected → A 侧已结束申请（伙伴在 A 的接口撤回、平台在 A 侧驳回）：同步结束流程实例，不回调 A
 *   billing.order_paid            → 缴费节点到账（A 把 billing 回调转成的事件；自建单和 A 的身份订单都按订单号匹配）
 *
 * 监听器必须幂等（A 对失败事件会整体重派，最多 5 次）：用事件 uid 在 pf_idempotency 记一笔「已处理」。
 */
class FlowEventListener
{
    public function __construct(private readonly CorePort $core) {}

    private function engine(): Engine
    {
        return app(Engine::class);
    }

    /** @param object $e App\Modules\Core\Events\PartnerEvent（type, payload, uid） */
    public function handle(object $e): void
    {
        $type = (string) $e->type;
        $p = (array) $e->payload;
        $key = 'evt:'.mb_substr((string) $e->uid, 0, 150);
        if (DB::table('pf_idempotency')->where('idem_key', $key)->exists()) {
            return;
        }
        match ($type) {
            'membership.applied' => $this->onApplied($p),
            'membership.upgrade_requested' => $this->onUpgrade($p),
            'membership.exit_applied' => $this->startFor($p, 'exit', $p['flow_code'] ?? null, null, 'skip', $p['reason'] ?? null, $p['applicant_user_id'] ?? null),
            'membership.renewal_due' => $this->onRenewalDue($p),
            'membership.withdrawn', 'membership.rejected' => $this->onCoreEnded($p, $type),
            'billing.order_paid' => app(PaymentService::class)->onPaid($p),
            default => null,
        };
        DB::table('pf_idempotency')->insertOrIgnore(['idem_key' => $key, 'company_id' => (int) ($p['company_id'] ?? 0), 'http_status' => 200, 'response' => '{}', 'created_at' => now()]);
    }

    private function onApplied(array $p): void
    {
        $mid = (int) ($p['membership_id'] ?? 0);
        if ($mid <= 0 || DB::table('pf_instances')->where('membership_id', $mid)->whereIn('purpose', ['onboard', 'add_role'])->exists()) {
            return;
        }
        try {
            // A 的套餐对该主体类型明确不挂门槛（threshold_by_subject，如自然人申请推广渠道）时带 threshold_skipped=true：
            // 不求值、不冻结门槛，否则会被挂载表里的兜底门槛判为不满足
            $th = ! empty($p['threshold_skipped']) ? 'skip' : 'cached';
            $this->startFor($p, 'onboard', $p['onboarding_flow_code'] ?? null, null, $th, null, $p['applicant_user_id'] ?? null);
        } catch (FlowException $ex) {
            if ($ex->errorCode === 'ELIGIBILITY_NOT_MET') {
                // 理论上 ApplicationGate 已拦住；几秒内指标变化导致不满足时按驳回处理（A 退回已付款）
                $this->core->endApplication($mid, 'REJECTED', '不满足申请条件', null);

                return;
            }
            if (in_array($ex->errorCode, ['STATE_CONFLICT'], true) && ($ex->data['state'] ?? '') === 'NO_FLOW') {
                // 没配入驻流程：身份停在「申请中」，给平台发待办人工处理（不自动开通，避免绕过审核）
                $this->core->todo('flow_missing', Engine::platformCompanyId(), null, '伙伴申请没有可用的入驻流程：身份 #'.$mid.'（'.($p['role_type_code'] ?? '').'）', 'platform-manage_partner-flows', null, 'flow-missing:'.$mid);
                Log::warning('partner.flow.no_onboarding_flow', $p);

                return;
            }
            throw $ex;
        }
    }

    private function onUpgrade(array $p): void
    {
        $mid = (int) ($p['membership_id'] ?? 0);
        try {
            $this->startFor($p + ['plan_code_override' => $p['to_plan_code'] ?? null], 'upgrade', $p['flow_code'] ?? null, isset($p['change_id']) ? (int) $p['change_id'] : null, 'force', null, null);
        } catch (FlowException $ex) {
            if (in_array($ex->errorCode, ['ELIGIBILITY_NOT_MET', 'STATE_CONFLICT', 'VALIDATION_FAILED'], true) && $mid > 0) {
                $this->core->cancelChange($mid, null);
                if (! empty($p['company_id'])) {
                    $this->core->notify('flow.upgrade_blocked', [['company_id' => (int) $p['company_id'], 'role' => 'SUPER_ADMIN']], ['message' => $ex->getMessage(), 'to_plan_code' => $p['to_plan_code'] ?? '',
                        // Y：没有模板时标题会显示成事件码，这里带上默认标题和正文
                        'title' => '升级申请未通过门槛，已撤销', 'content' => '升级到 '.($p['to_plan_code'] ?? '').' 的申请未通过门槛：'.$ex->getMessage(), 'link' => 'partner-center_memberships'], ['inbox']);
                }

                return;
            }
            throw $ex;
        }
    }

    private function onRenewalDue(array $p): void
    {
        $flow = $p['renew_flow_code'] ?? null;
        $mid = (int) ($p['membership_id'] ?? 0);
        if (empty($flow) || $mid <= 0) {
            return; // 没配续费流程：A 自己处理续费提醒与续费单
        }
        if (DB::table('pf_instances')->where('membership_id', $mid)->where('purpose', 'renew')->whereNotIn('status', Engine::TERMINAL)->exists()) {
            return;
        }
        try {
            $this->startFor($p, 'renew', (string) $flow, null, 'skip', null, null, 'system');
        } catch (FlowException $ex) {
            if (in_array($ex->errorCode, ['DUPLICATE', 'STATE_CONFLICT'], true)) {
                Log::info('partner.flow.renew_not_started', ['membership_id' => $mid, 'error' => $ex->getMessage()]);

                return;
            }
            throw $ex;
        }
    }

    /** A 侧已结束申请：流程实例跟着结束（actor.type=core，Engine 不再回调 A） */
    private function onCoreEnded(array $p, string $type): void
    {
        $mid = (int) ($p['membership_id'] ?? 0);
        $e = $this->engine();
        foreach (DB::table('pf_instances')->where('membership_id', $mid)->whereNotIn('status', Engine::TERMINAL)->pluck('id') as $id) {
            $e->tx(function () use ($e, $id, $type, $p): void {
                $inst = $e->lock((int) $id);
                if (in_array($inst->status, Engine::TERMINAL, true)) {
                    return;
                }
                $e->finish($inst, $type === 'membership.withdrawn' ? 'withdrawn' : 'terminated', (string) ($p['reason'] ?? '身份申请已在伙伴中心结束'), ['type' => 'core']);
            });
        }
    }

    private function startFor(array $p, string $purpose, ?string $flowCode, ?int $changeId, string $threshold, ?string $reason, mixed $userId, string $by = 'user'): void
    {
        $this->engine()->start([
            'company_id' => (int) ($p['company_id'] ?? 0),
            'subject_id' => isset($p['subject_id']) ? (int) $p['subject_id'] : null,
            'subject_type' => $p['subject_type'] ?? null,
            'user_id' => $userId !== null ? (int) $userId : null,
            'role_type_code' => (string) ($p['role_type_code'] ?? ''),
            'plan_code' => $p['plan_code_override'] ?? $p['plan_code'] ?? null,
            'purpose' => $purpose,
            'by' => $by,
            'membership_id' => isset($p['membership_id']) ? (int) $p['membership_id'] : null,
            'flow_code' => $flowCode,
            'change_id' => $changeId,
            'threshold' => $threshold,
            'reason' => $reason,
        ], ['type' => $by === 'system' ? 'system' : 'company', 'id' => $userId !== null ? (int) $userId : null]);
    }
}
