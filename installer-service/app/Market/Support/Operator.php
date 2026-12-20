<?php

namespace App\Market\Support;

/**
 * 审核沙箱试装（smoke_install / upgrade_drill，以及经 InstallService 装进沙箱）回写上游时带的操作人（X-User-Id / X-Operator-Id）。
 * 上游 company-service 建系统要求 X-User-Id > 0（否则 422「请求头用户 ID 无效」），写表单定义又要求该用户是本企业超管；
 * 试装没有「点按钮的人」，原先传 0，在真实服务上一步都写不进去（MD 端到端发现；MI 的测试用 EmulatedWriter 不校验）。
 * 现在：建审核沙箱时把系统操作人 MARKET_SYSTEM_OPERATOR_ID（默认 1）交给 company-service 记成创建人（建库时被加成超管），试装都用它。
 * 客户企业里的写（安装 / 升级 / 修复 / 卸载）仍用真实操作人，不走这里的兜底。
 */
final class Operator
{
    public static function id(int $operator): int
    {
        return $operator > 0 ? $operator : max(1, (int) config('installer_market.system_operator_id', 1));
    }
}
