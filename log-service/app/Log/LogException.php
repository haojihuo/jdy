<?php

namespace App\Log;

use RuntimeException;

/** 业务拒绝：渲染成 {code, message, data}（bootstrap/app.php） */
class LogException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 400, public readonly mixed $data = null)
    {
        parent::__construct($message);
    }
}
