<?php

namespace App\Domain\SystemColumns;

/**
 * 乐观锁版本冲突（重命名/移动等带 version 校验的写操作）。
 */
class SystemColumnVersionConflictException extends \RuntimeException
{
}
