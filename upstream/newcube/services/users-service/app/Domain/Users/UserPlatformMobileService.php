<?php

namespace App\Domain\Users;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

/**
 * 企业管理员修改成员平台手机号（服务间调用）。
 */
class UserPlatformMobileService
{
    private const MOBILE_REGEX = '/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/';

    /**
     * @return array{id: int, mobile: string}
     *
     * @throws ValidationException
     */
    public function updateForCompanyMember(
        int $userId,
        string $mobile,
        int $companyId,
        ?int $operatorUserId = null
    ): array {
        $mobile = trim($mobile);
        if ($mobile === '') {
            ApiError::field('USER_MOBILE_REQUIRED', 'mobile', 'users.mobile_required');
        }

        if (! preg_match(self::MOBILE_REGEX, $mobile)) {
            ApiError::field('USER_MOBILE_INVALID', 'mobile', 'users.mobile_invalid');
        }

        if ($userId <= 0 || $companyId <= 0) {
            ApiError::field('USER_ID_INVALID', 'user_id', 'users.user_id_invalid');
        }

        /** @var User|null $user */
        $user = User::query()->find($userId);
        if ($user === null) {
            ApiError::field('USER_NOT_FOUND', 'user_id', 'users.not_found');
        }

        $membership = UserCompany::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->first();

        if ($membership === null) {
            ApiError::field('USER_NOT_IN_COMPANY', 'company_id', 'users.not_in_company');
        }

        if ((string) ($user->mobile ?? '') === $mobile) {
            return [
                'id' => (int) $user->id,
                'mobile' => $mobile,
            ];
        }

        $existing = User::query()->where('mobile', $mobile)->first();
        if ($existing !== null && (int) $existing->id !== $userId) {
            ApiError::field('USER_MOBILE_TAKEN', 'mobile', 'users.mobile_taken');
        }

        $user->forceFill(['mobile' => $mobile])->save();

        return [
            'id' => (int) $user->id,
            'mobile' => $mobile,
        ];
    }
}
