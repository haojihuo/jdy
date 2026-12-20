<?php

namespace App\Domain\Org;

/**
 * 部门操作冲突：同级重名、存在子部门/成员、非法移动等。
 */
class OrgDeptConflictException extends \RuntimeException
{
}
