<?php

namespace App\Tools\Definition;

use InvalidArgumentException;

/** 工具定义不合法（入参 / 出参 / 逻辑）。errors 是逐条可展示给用户的中文说明 */
class ToolDefinitionException extends InvalidArgumentException
{
    /** @param  list<string>  $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct($errors[0] ?? \App\Extensions\Wording::of('工具定义不合法'));
    }
}
