<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/**
 * 用途内置终态效果（P2 C10、§3.5）：到达「结束（通过）」时自动执行，调 A 的 PartnerLifecycle（只有 A 改身份状态）。
 *   onboard / add_role → activate（membership_id 未知时传 0，A 按 context 建主体与身份再激活）
 *   upgrade            → applyPlanChange(to, NOW)
 *   downgrade          → applyPlanChange(to, 结束节点配置 effect_when，默认 PERIOD_END)
 *   renew              → renew（A 无此方法时 activate(context.purpose=renew)）
 *   reactivate         → reactivate（同上）
 *   exit               → startExitSettlement
 *   profile_change     → 发 flow.profile_change_approved（A / D 把表单变更写进档案 / 主页）
 * 在 savepoint 里执行：失败时回滚 A 的部分写入，返回错误信息（引擎把结束节点标 failed，等人工重试）。
 */
class EndEffects
{
    public function apply(object $inst, array $node, Engine $e): ?string
    {
        $ctx = $this->context($inst, $e) + ['effect_when' => (string) ($node['config']['effect_when'] ?? '')];
        try {
            DB::transaction(function () use ($inst, $ctx, $e): void {
                $mid = (int) ($inst->membership_id ?? 0);
                if ($mid === 0 && in_array($inst->purpose, ['onboard', 'add_role'], true)) {
                    $mid = $this->findApplyingMembership($inst, $e);
                    if ($mid > 0) {
                        DB::table('pf_instances')->where('id', $inst->id)->update(['membership_id' => $mid]);
                        $inst->membership_id = $mid;
                    }
                }
                switch ($inst->purpose) {
                    case 'onboard':
                    case 'add_role':
                        $e->core->activate($mid, $ctx);
                        break;
                    case 'upgrade':
                        $e->core->applyPlanChange($mid, (string) $inst->to_plan_code, $ctx['effect_when'] !== '' ? $ctx['effect_when'] : 'NOW');
                        break;
                    case 'downgrade':
                        $e->core->applyPlanChange($mid, (string) $inst->to_plan_code, $ctx['effect_when'] !== '' ? $ctx['effect_when'] : 'PERIOD_END');
                        break;
                    case 'renew':
                        $e->core->renew($mid, $ctx);
                        break;
                    case 'reactivate':
                        $e->core->reactivate($mid, $ctx);
                        break;
                    case 'exit':
                        $e->core->startExitSettlement($mid, (string) ($ctx['form']['reason'] ?? $e->vars($inst)['apply.reason'] ?? '伙伴申请退出（'.$inst->instance_no.'）'));
                        break;
                    case 'profile_change':
                        $e->core->emit('flow.profile_change_approved', $e->basePayload($inst) + ['form' => $ctx['form'], 'files' => $ctx['files']], 'flow:'.$inst->instance_no.':profile_change');
                        break;
                }
            });
        } catch (\Throwable $ex) {
            return $ex->getMessage() !== '' ? $ex->getMessage() : get_class($ex);
        }

        return null;
    }

    private function findApplyingMembership(object $inst, Engine $e): int
    {
        $s = $e->core->subjectByCompany((int) $inst->company_id);
        if ($s === null) {
            return 0;
        }
        foreach ($e->core->memberships((int) $s['id']) as $m) {
            if (($m['role_type_code'] ?? '') === $inst->role_type_code && in_array($m['status'] ?? '', ['APPLYING', 'ONBOARDING'], true)) {
                return (int) $m['id'];
            }
        }

        return 0;
    }

    /** 给 A 的上下文：申请信息 + 已付费用 + 表单数据（表单字段按 code 平铺，exit 的退出原因等从这里取） */
    public function context(object $inst, Engine $e): array
    {
        $vars = $e->vars($inst);
        $form = [];
        $files = [];
        foreach ($vars as $k => $v) {
            if (str_starts_with($k, 'form.')) {
                $form[substr($k, strpos($k, '.', 5) + 1)] = $v;
            } elseif (str_starts_with($k, 'file.')) {
                $files[substr($k, strpos($k, '.', 5) + 1)] = $v;
            }
        }
        $reviewPlan = null;
        foreach ($vars as $k => $v) {
            if (str_starts_with($k, 'review.') && str_ends_with($k, '.plan_code') && is_string($v) && $v !== '') {
                $reviewPlan = $v; // 审核人核定档位
            }
        }

        $waived = ! empty($vars['pay.waived']);

        return [
            // A 的 activate() 认的键：flow_instance_id、operator_id（有值时记为平台操作）、payment_waived、reason
            'flow_instance_id' => $inst->instance_no, 'payment_waived' => $waived,
            'operator_id' => $waived && ! empty($vars['pay.waived_by']) ? (int) $vars['pay.waived_by'] : null,
            'reason' => $waived ? '平台干预免缴后通过（'.$inst->instance_no.'）' : '入驻流程通过（'.$inst->instance_no.'）',
            'change_id' => $vars['apply.change_id'] ?? null,
            'purpose' => $inst->purpose, 'instance_no' => $inst->instance_no, 'company_id' => (int) $inst->company_id,
            'subject_id' => $inst->subject_id ? (int) $inst->subject_id : null, 'subject_type' => $vars['apply.subject_type'] ?? null,
            'applicant_user_id' => $inst->applicant_user_id ? (int) $inst->applicant_user_id : null,
            'role_type_code' => $inst->role_type_code, 'plan_code' => $reviewPlan ?? $inst->to_plan_code, 'from_plan_code' => $inst->from_plan_code,
            'payments' => array_values(array_filter(app(PaymentService::class)->summary((int) $inst->id), static fn ($p) => $p['status'] === 'PAID')),
            'form' => $form, 'files' => $files, 'threshold_snapshot_at' => J::dec($inst->threshold_snapshot)['evaluated_at'] ?? null,
        ];
    }
}
