<?php

namespace App\Support\Jdy2;

use App\Models\Company;
use App\Models\Tenant\IamUser;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：「谁能动谁的账号」唯一的一把尺子。
 *
 * 一直生效：不能动级别比自己高的人。
 * PEER_ACCOUNT_GUARD 打开后：对方级别必须**低于**自己，同级也不行；企业创建人单独排在超级管理员上面，否则没有人能管别的超级管理员。
 * ADMIN_FIRST_LOGIN_GUARD 打开后：没登录过的管理员，手机号和微信代绑只有超级管理员能改（能改手机号的本来就只有没登录过的账号）。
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

    public static function peerGuard(): bool
    {
        return (bool) config('jdy2.peer_account_guard', false);
    }

    /** 能不能管对方的账号 */
    public static function mayManage(int $operatorRank, int $targetRank): bool
    {
        return self::peerGuard() ? $operatorRank > $targetRank : $operatorRank >= $targetRank;
    }

    /** 能不能改对方的登录方式（手机号、微信代绑） */
    public static function mayChangeLogin(int $operatorRank, int $targetRank): bool
    {
        return self::mayManage($operatorRank, $targetRank)
            && ! ((bool) config('jdy2.admin_first_login_guard', false) && $targetRank >= 2 && $operatorRank < 3);
    }

    /** 开关没开时不区分创建人（返回 0） */
    public static function creatorOf(int $companyId): int
    {
        return $companyId > 0 && self::peerGuard() ? (int) (Company::query()->whereKey($companyId)->value('creator_user_id') ?? 0) : 0;
    }
}
