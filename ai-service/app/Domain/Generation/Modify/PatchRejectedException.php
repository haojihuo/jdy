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
    /**
     * @param  ?string  $skipNote  复测 F7 · R1：不是错、只是这一项不用做（同名字段已经有了）。给了这句话就只跳过这一条、
     *                             照实告诉客户一次，不当错误回灌给模型（以前整批打回、修复环里模型又把它加回来）
     */
    public function __construct(string $message, public readonly ?string $hint = null, public readonly ?string $skipNote = null)
    {
        parent::__construct($message);
    }

    public static function of(string $message, ?string $hint = null): self
    {
        return new self($message, $hint);
    }
}
