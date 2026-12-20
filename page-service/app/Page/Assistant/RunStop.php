<?php

namespace App\Page\Assistant;

use RuntimeException;

/** 这一轮任务到此为止（超了上限、原地打转……）。errorCode 是给界面的 error 事件里的 code。 */
final class RunStop extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly bool $retryable = true)
    {
        parent::__construct($message);
    }
}
