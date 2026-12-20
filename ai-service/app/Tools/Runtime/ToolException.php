<?php

namespace App\Tools\Runtime;

use RuntimeException;

/**
 * 工具运行期错误。status 直接映射 HTTP：
 *   400 输入不对（缺必填 / 图取不到 / 识别不出）     code TOOL_BAD_INPUT
 *   403 没权限（栏目不可写 / 私有工具）             code TOOL_FORBIDDEN
 *   404 工具 / 版本不存在                            code TOOL_NOT_FOUND
 *   409 工具未发布 / 已停用                          code TOOL_NOT_AVAILABLE
 *   502 / 503 依赖服务不可用（模型 / OCR / 取图）     code TOOL_UPSTREAM
 * 失败一律不扣点（模型没真正跑完就不会有 usage；OCR 固定点只在成功后记）。
 */
class ToolException extends RuntimeException
{
    /** @param  array<string, mixed>  $extra */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status,
        public readonly bool $retryable = false,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message): self
    {
        return new self($message, 'TOOL_BAD_INPUT', 400);
    }

    public static function missing(string $label): self
    {
        return new self("缺少必填入参「{$label}」", 'TOOL_BAD_INPUT', 400);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, 'TOOL_FORBIDDEN', 403);
    }

    public static function notFound(string $message = '工具不存在'): self
    {
        return new self($message, 'TOOL_NOT_FOUND', 404);
    }

    public static function notAvailable(string $message): self
    {
        return new self($message, 'TOOL_NOT_AVAILABLE', 409);
    }

    public static function needOutputs(): self
    {
        return new self('这个工具的出参由挂载时的目标字段决定，运行时必须带 dynamic_outputs', 'TOOL_BAD_INPUT', 400);
    }

    public static function unavailable(string $message, bool $retryable = false): self
    {
        return new self($message, 'TOOL_UPSTREAM', 503, $retryable);
    }

    public static function internal(string $message): self
    {
        return new self($message, 'TOOL_INTERNAL', 500);
    }

    /** @return array<string, mixed> */
    public function toResponse(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage(), 'retryable' => $this->retryable] + $this->extra;
    }}
