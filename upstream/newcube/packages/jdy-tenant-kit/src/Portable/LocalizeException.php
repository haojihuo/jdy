<?php

namespace Jdy2\TenantKit\Portable;

/**
 * 安装时遇到解析不了的引用（M3 风险 R1：Localizer 遇到未解析的引用就抛错，不留空、不留源企业 id）。
 */
final class LocalizeException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?string $ref = null, public readonly ?string $path = null)
    {
        parent::__construct($message);
    }
}
