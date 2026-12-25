<?php

namespace App\Billing\Upstream;

use RuntimeException;

/** 上游回了非 2xx。带上状态码和业务码，调用方才能分清「以后会好」（5xx、限流）和「再试也没用」（企业不存在、沙箱）。 */
class UpstreamHttpException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly string $errorCode = '')
    {
        parent::__construct($message);
    }
}
