<?php

namespace App\Modules\Eligibility\Services;

use App\Modules\Core\Contracts\ApplicationGate;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * A 的申请闸（契约 §4 ApplicationGate）：POST /api/v1/partner/memberships 建身份前调用。
 * 1) 被驳回后的冷却期（P2 §4.6）：冷却期内拒绝（409 COOLDOWN）；
 * 2) 门槛：服务端强制重算（不信任前端看到的进度），不满足且门槛组「不满足禁止申请」时抛 412 ELIGIBILITY_NOT_MET，items 同企业端进度接口；
 *    通过时 B 的监听器随后用刚算好的值把门槛冻结进流程实例（threshold=cached）。
 * 自然人主体没有企业：企业类指标按「暂不可用」处理（门槛组应只用人员类条件，见交接单已知问题）。
 */
class EligibilityGate implements ApplicationGate
{
    public function __construct(private readonly ThresholdService $thresholds) {}

    public function check(int $subjectId, string $roleTypeCode, string $planCode, array $context): void
    {
        $companyId = (int) ($context['company_id'] ?? 0);
        $last = DB::table('pf_instances')->where('role_type_code', $roleTypeCode)->whereIn('purpose', ['onboard', 'add_role'])->where('status', 'rejected')
            ->where(fn ($q) => $companyId > 0 ? $q->where('company_id', $companyId) : $q->where('subject_id', $subjectId))
            ->whereNotNull('cooldown_until')->orderByDesc('id')->first();
        if ($last !== null && strtotime((string) $last->cooldown_until) > time()) {
            throw new PartnerException('COOLDOWN', '被驳回后的冷却期内，'.$last->cooldown_until.' 之后可以再申请', 409, ['until' => (string) $last->cooldown_until]);
        }
        $eval = $this->thresholds->evaluateFor($companyId, $roleTypeCode, $planCode, 'onboard', true);
        if (! $eval['passed'] && $eval['block_apply']) {
            throw PartnerException::eligibilityNotMet(RuleEvaluator::failedLeaves($eval));
        }
    }
}
