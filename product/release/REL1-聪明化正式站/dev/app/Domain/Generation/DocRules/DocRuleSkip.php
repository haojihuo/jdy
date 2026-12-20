<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * F5（HK5 H5）：生成规则里某一项带不过去（类型对不上、明细里的一项带成一项）。
 * 只跳过这一项、照实告诉客户，不整条驳回；继承 PatchRejectedException，漏接时仍按驳回处理。
 */
final class DocRuleSkip extends PatchRejectedException
{
}
