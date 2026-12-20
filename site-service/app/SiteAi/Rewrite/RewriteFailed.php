<?php

namespace App\SiteAi\Rewrite;

use RuntimeException;

final class RewriteFailed extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
