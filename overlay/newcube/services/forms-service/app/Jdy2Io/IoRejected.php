<?php

namespace App\Jdy2Io;

/**
 * jdy2 overlay（第四波 Z1）：导入导出接口整体拒绝（不是某一行出错）时抛这个，控制器按 status / code 原样回。
 */
final class IoRejected extends \RuntimeException
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $data = [],
    ) {
        parent::__construct($message);
    }
}
