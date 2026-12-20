<?php

namespace App\Domain\PlatformContent;

use Jdy2\OpsClient\SameStaff;

/** 双人复核认人（RT1）：任何一方查不到员工身份、员工对照表读不到或过期，一律拒绝，不退回按账号比。是不是同一人由各处先判 */
final class StaffReview
{
    public static function assertRequester(int $user): void
    {
        self::refuse(class_exists(SameStaff::class) ? SameStaff::problem($user) : 'STAFF_MAP_UNAVAILABLE', true);
    }

    public static function assertPair(int $requester, int $reviewer): void
    {
        $problem = class_exists(SameStaff::class) ? SameStaff::pair($requester, $reviewer) : 'STAFF_MAP_UNAVAILABLE';
        if ($problem === 'SAME_PERSON') {
            throw new ContentException(403, 'TWO_PERSON_REQUIRED', '不能复核自己提交的申请，请另一位平台管理员复核。');
        }
        self::refuse($problem, false);
    }

    private static function refuse(?string $problem, bool $requesting): void
    {
        if ($problem !== null) {
            throw new ContentException(409, $problem, class_exists(SameStaff::class) ? SameStaff::message($problem, $requesting) : '员工登记组件没有装好，暂时不能审核，请联系运维');
        }
    }
}
