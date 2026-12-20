<?php

namespace App\Domain\Org;

/**
 * 部门节点不存在或不属于当前企业。
 */
class OrgDeptNotFoundException extends \RuntimeException
{
}
