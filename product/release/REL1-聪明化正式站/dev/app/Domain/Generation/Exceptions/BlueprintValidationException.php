<?php

namespace App\Domain\Generation\Exceptions;

use App\Domain\Generation\Contract\ValidationResult;
use RuntimeException;

/**
 * 人工提交的蓝图编辑不合法。
 *
 * 和 GenerationFailedException 的区别：这个是人填错了，要把问题清单原样
 * 回给前端让用户改；那个是模型没写对，要回灌给模型让它改。
 */
class BlueprintValidationException extends RuntimeException
{
    public function __construct(public readonly ValidationResult $validation, string $message = '提交的内容不合法。')
    {
        parent::__construct($message);
    }

    public static function of(ValidationResult $validation): self
    {
        $first = $validation->errors()[0] ?? null;

        return new self($validation, $first?->message ?? '提交的内容不合法。');
    }
}
