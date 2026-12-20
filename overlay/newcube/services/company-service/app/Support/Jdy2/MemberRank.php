<?php

namespace App\Support\Jdy2;

use App\Models\Company;
use App\Models\Tenant\IamUser;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：「谁能动谁的账号」唯一的一把尺子。
 *
 * 规则：改别人的手机号、账号状态、角色，移除、代绑微信，都要求对方级别**低于**自己；级别相同也不行。
 * 企业创建人单独排在超级管理员上面：否则规则一收紧，就没有人能管理别的超级管理员了。
 */
final class MemberRank
{
    public const CREATOR = 4;

    private const LEVELS = [
        IamUser::PERMISSION_EMPLOYEE => 1,
        IamUser::PERMISSION_ADMIN => 2,
        IamUser::PERMISSION_SUPER_ADMIN => 3,
    ];

    /** 级别为空（不在职、不是成员）算 0 */
    public static function of(int $creatorUserId, int $userId, ?string $level): int
    {
        $rank = self::LEVELS[$level ?? ''] ?? 0;

        return $rank === 3 && $creatorUserId > 0 && $userId === $creatorUserId ? self::CREATOR : $rank;
    }

    public static function creatorOf(int $companyId): int
    {
        return $companyId > 0 ? (int) (Company::query()->whereKey($companyId)->value('creator_user_id') ?? 0) : 0;
    }
}
