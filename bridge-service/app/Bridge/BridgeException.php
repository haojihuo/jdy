<?php

namespace App\Bridge;

use RuntimeException;

/**
 * 桥内部统一的业务异常：带机器可读 code、HTTP 状态与给人看的 message（不含明文手机号 / token）。
 */
class BridgeException extends RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['ok' => false, 'code' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra;
    }

    public static function unauthorized(string $code, string $message): self
    {
        return new self($code, $message, 401);
    }

    public static function conflict(string $code, string $message, array $extra = []): self
    {
        return new self($code, $message, 409, $extra);
    }

    public static function upstream(string $message): self
    {
        return new self('UPSTREAM_UNAVAILABLE', $message, 503);
    }
}
