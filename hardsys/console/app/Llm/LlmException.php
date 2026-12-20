<?php

namespace App\Llm;

use RuntimeException;

class LlmException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $provider,
        public readonly string $model,
        public readonly bool $retryable,
        public readonly ?int $httpStatus = null,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message);
    }
}
