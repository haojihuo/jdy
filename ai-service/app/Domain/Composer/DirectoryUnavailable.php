<?php

namespace App\Domain\Composer;

use RuntimeException;

/** 组织通讯录暂时问不到。和「查无此人」是两回事，调用方要分开说。 */
final class DirectoryUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('暂时查不到组织成员，请稍后再试。');
    }
}
