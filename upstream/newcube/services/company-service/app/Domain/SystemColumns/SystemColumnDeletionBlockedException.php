<?php

namespace App\Domain\SystemColumns;

/**
 * 非空分组在 cascade=false 时被拒绝删除。
 */
class SystemColumnDeletionBlockedException extends \RuntimeException
{
}
