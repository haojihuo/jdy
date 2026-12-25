<?php

namespace Jdy2\TenantKit\Archive;

/** 包文件不合规（压缩包安全、校验和、签名、结构）。code 给 installer 落 lint / 任务错误用。 */
final class ArchiveException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly ?string $entry = null)
    {
        parent::__construct($message);
    }
}
