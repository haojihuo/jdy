<?php

namespace Jdy2\TenantKit\Merge;

use RuntimeException;

final class WriteFailure extends RuntimeException
{
    public function __construct(public readonly string $step, public readonly string $objectKey, string $message, public readonly int $httpStatus = 0)
    {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['step' => $this->step, 'object_key' => $this->objectKey, 'message' => $this->getMessage(), 'http_status' => $this->httpStatus];
    }
}
