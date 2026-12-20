<?php

namespace App\Insight\Tools;

/**
 * 工具执行失败。message 是给模型看的（它要据此换个查法或向用户解释），
 * code 给前端 / 日志分类，detail 只进日志。
 */
class ToolException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $toolCode = 'tool_error',
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message);
    }
}
