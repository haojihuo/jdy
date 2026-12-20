<?php

namespace App\Domain\Users;

use App\Domain\Auth\AuthConstants;
use App\Models\UserCompany;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

/**
 * 企业管理员修改成员在企业内的状态（服务间调用）。
 */
class UserCompanyMemberStatusService
{
    /**
     * @return array{user_id: int, company_id: int, member_status: string}
     *
     * @throws ValidationException
     */
    public function updateForCompanyMember(
        int $userId,
        int $companyId,
        string $memberStatus,
        ?int $operatorUserId = null
    ): array {
        if ($userId <= 0 || $companyId <= 0) {
            ApiError::field('USER_ID_INVALID', 'user_id', 'users.user_id_invalid');
        }

        $memberStatus = trim($memberStatus);
        if (! in_array($memberStatus, [AuthConstants::MEMBERSHIP_ACTIVE, AuthConstants::MEMBERSHIP_FROZEN], true)) {
            ApiError::field('MEMBER_STATUS_INVALID', 'member_status', 'users.member_status_invalid');
        }

        /** @var UserCompany|null $membership */
        $membership = UserCompany::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->first();

        if ($membership === null) {
            ApiError::field('USER_NOT_IN_COMPANY', 'company_id', 'users.not_in_company');
        }

        if ($membership->is_owner && $memberStatus === AuthConstants::MEMBERSHIP_FROZEN) {
            ApiError::field('MEMBER_CANNOT_FREEZE_OWNER', 'member_status', 'users.cannot_freeze_owner');
        }

        if ((string) $membership->member_status === $memberStatus) {
            return [
                'user_id' => $userId,
                'company_id' => $companyId,
                'member_status' => $memberStatus,
            ];
        }

        $payload = ['member_status' => $memberStatus];

        if ($memberStatus === AuthConstants::MEMBERSHIP_FROZEN) {
            $payload['frozen_at'] = now();
            $payload['frozen_by_user_id'] = $operatorUserId;
            $payload['frozen_reason'] = null;
        } else {
            $payload['frozen_at'] = null;
            $payload['frozen_by_user_id'] = null;
            $payload['frozen_reason'] = null;
        }

        $membership->forceFill($payload)->save();

        return [
            'user_id' => $userId,
            'company_id' => $companyId,
            'member_status' => $memberStatus,
        ];
    }
}
