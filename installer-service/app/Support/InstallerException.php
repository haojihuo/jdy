<?php

namespace App\Support;

use RuntimeException;

class InstallerException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 400, public readonly ?array $data = null)
    {
        parent::__construct($message);
    }
}
