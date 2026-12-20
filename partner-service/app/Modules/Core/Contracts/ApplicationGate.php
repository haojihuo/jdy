<?php

namespace App\Modules\Core\Contracts;

/**
 * 申请前的门槛校验挂点（B 包实现并在自己的 <M>ServiceProvider 里 bind 到容器）。
 * Core 的 POST /api/v1/partner/memberships 建申请前调 check()；不满足时抛 PartnerException::eligibilityNotMet($items)（412）。
 * 默认实现 NullApplicationGate 直接放行（B 没部署时，申请只做 Core 层面的校验）。
 */
interface ApplicationGate
{
    /** @param array<string, mixed> $context {company_id, user_id, subject_type, months} */
    public function check(int $subjectId, string $roleTypeCode, string $planCode, array $context): void;
}
