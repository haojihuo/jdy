<?php

namespace App\Jdy2SystemTrash\Purge;

use RuntimeException;

/** 停在当前这一步：已经做完的有登记，下次接着做。refused = 核对没通过（不是出错）。 */
final class PurgeStop extends RuntimeException
{
    public function __construct(string $message, public readonly bool $refused = false)
    {
        parent::__construct($message);
    }
}
