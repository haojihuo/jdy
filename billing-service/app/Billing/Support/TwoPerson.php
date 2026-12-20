<?php

namespace App\Billing\Support;

use Jdy2\OpsClient\SameStaff;

/**
 * 双人操作的唯一判断（S13-2、RT1）。本服务里凡是「发起人 ≠ 审批人」「初审人 ≠ 复核人」都用这里，不要直接比账号编号。
 *   - 发起时调 assertRequester：查不到员工身份就别让单子建出来，免得卡在待审。
 *   - 通过时调 assertPair：同一位员工的两个账号、任何一方查不到员工身份、员工对照表读不到或过期，一律拒绝，不退回按账号比。
 *   - 驳回、撤回只用 same：不动钱，要留着给查不到身份的旧单子收尾。
 */
final class TwoPerson
{
    /** 认得出是同一个人。false 不代表是两个人，不能用来放行 */
    public static function same(int $a, int $b): bool
    {
        return ($a > 0 && $a === $b) || (class_exists(SameStaff::class) && SameStaff::same($a, $b));
    }

    public static function assertRequester(int $user): void
    {
        self::refuse(class_exists(SameStaff::class) ? SameStaff::problem($user) : 'STAFF_MAP_UNAVAILABLE', true);
    }

    /** 初审人（还没有第二个人可比） */
    public static function assertReviewer(int $user): void
    {
        self::refuse(class_exists(SameStaff::class) ? SameStaff::problem($user) : 'STAFF_MAP_UNAVAILABLE', false);
    }

    /**
     * @param  BillingException  $same  是同一个人时抛的错（各处的错误码不一样，保持原样）
     * @param  bool  $outside  发起人本来就不是平台员工（客户、服务商、系统任务）：只查审批人
     */
    public static function assertPair(int $requester, int $reviewer, BillingException $same, bool $outside = false): void
    {
        if (self::same($requester, $reviewer)) {
            throw $same;
        }
        self::refuse(class_exists(SameStaff::class) ? SameStaff::pair($requester, $reviewer, $outside) : 'STAFF_MAP_UNAVAILABLE', false);
    }

    /** partner-service 代系统发起的资金操作（到期退保证金等）用的是这个固定账号，它不代表某个人；真正的两位审核人由 partner-service 先查过 */
    public static function isSystem(int $user): bool
    {
        return $user > 0 && $user === (int) config('billing.partner.system_operator_id', 1);
    }

    private static function refuse(?string $problem, bool $requesting): void
    {
        if ($problem !== null) {
            throw BillingException::conflict($problem, class_exists(SameStaff::class) ? SameStaff::message($problem, $requesting) : '员工登记组件没有装好，暂时不能审核，请联系运维');
        }
    }
}
