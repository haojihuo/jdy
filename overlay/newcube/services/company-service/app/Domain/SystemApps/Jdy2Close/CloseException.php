<?php

namespace App\Domain\SystemApps\Jdy2Close;

use RuntimeException;

/** 关闭 / 恢复 / 删除 / 找回时给人看的拒绝原因（契约 product/60 §3.1）。 */
final class CloseException extends RuntimeException
{
    public function __construct(public readonly int $http, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(404, 'SYSTEM_APP_NOT_FOUND', '没有找到这个系统，可能已经被删除');
    }
}
