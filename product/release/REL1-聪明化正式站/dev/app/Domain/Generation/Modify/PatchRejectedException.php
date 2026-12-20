<?php

namespace App\Domain\Generation\Modify;

use RuntimeException;

/**
 * 单条操作被拒。
 *
 * 不是整批失败：其余操作照常应用，这一条连带 hint 一起回灌给模型，
 * 让它在同一轮对话里改对，而不是把「有一条不合法」变成「什么都没改」。
 */
class PatchRejectedException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $hint = null)
    {
        parent::__construct($message);
    }

    public static function of(string $message, ?string $hint = null): self
    {
        return new self($message, $hint);
    }
}
