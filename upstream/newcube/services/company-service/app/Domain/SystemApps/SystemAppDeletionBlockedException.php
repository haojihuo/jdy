<?php

namespace App\Domain\SystemApps;

/**
 * 系统应用下仍有栏目业务数据时拒绝删除。
 */
class SystemAppDeletionBlockedException extends \RuntimeException
{
}
