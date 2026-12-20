<?php

namespace App\Domain\Org;

/**
 * 成员添加/删除冲突：重复加入、工号重复、用户未注册等。
 */
class OrgMemberConflictException extends \RuntimeException
{
}
