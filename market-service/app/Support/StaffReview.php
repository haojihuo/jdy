<?php

namespace App\Support;

use Jdy2\OpsClient\SameStaff;

/**
 * 双人审核认人（RT1）：同一位员工、任何一方查不到员工身份、员工对照表读不到或过期，一律拒绝，不退回按账号比。
 */
final class StaffReview
{
    /** 平台的人发起要别人审核的操作（含会生成待审退款的裁定） */
    public static function assertRequester(int $user): void
    {
        self::refuse(class_exists(SameStaff::class) ? SameStaff::problem($user) : 'STAFF_MAP_UNAVAILABLE', true);
    }

    /** $outside = true：发起人本来就不是平台员工（服务商提审），只查审核人 */
    public static function assertPair(int $requester, int $reviewer, bool $outside = false): void
    {
        if ($reviewer <= 0 || $reviewer === $requester) {
            throw MarketException::dualReviewRequired();
        }
        $problem = class_exists(SameStaff::class) ? SameStaff::pair($requester, $reviewer, $outside) : 'STAFF_MAP_UNAVAILABLE';
        if ($problem === 'SAME_PERSON') {
            throw MarketException::dualReviewRequired();
        }
        self::refuse($problem, false);
    }

    private static function refuse(?string $problem, bool $requesting): void
    {
        if ($problem !== null) {
            throw new MarketException($problem, class_exists(SameStaff::class) ? SameStaff::message($problem, $requesting) : '员工登记组件没有装好，暂时不能审核，请联系运维', 409);
        }
    }
}
