<?php

namespace App\Domain\Actions;

use RuntimeException;

/**
 * 这件事不能做 / 没做成，message 直接给用户看（说清原因和怎么办，不出现技术词）。
 *
 * clarify = true：还差信息，用户补一句就能接着做；false：做不到。
 */
class ActionRefused extends RuntimeException
{
    public function __construct(string $message, public readonly bool $clarify = false)
    {
        parent::__construct($message);
    }

    public static function ask(string $message): self
    {
        return new self($message, true);
    }
}
