<?php

namespace App\SiteAi\Llm;

use RuntimeException;

/** 模型调用失败。reason：NO_MODEL / TRANSIENT / RATE_LIMIT / REFUSED / BAD_REQUEST / BAD_OUTPUT */
final class LlmFailure extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
