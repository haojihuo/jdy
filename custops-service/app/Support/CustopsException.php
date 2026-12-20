<?php

namespace App\Support;

use RuntimeException;

/** 业务拒绝：由 bootstrap/app.php 统一渲染成 {code, message, data} */
class CustopsException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 400, public readonly mixed $data = null)
    {
        parent::__construct($message);
    }
}
