<?php

namespace App\Domain\Generation\Contract;

/**
 * 一条校验问题。error 会阻塞导入，warning / info 只提示。
 *
 * path 用蓝图内的定位路径（如 forms.frm_customer.fields.3），前端据此
 * 让问题清单可点击跳转到出错的字段。
 */
class ValidationIssue
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const INFO = 'info';

    public function __construct(
        public readonly string $level,
        public readonly string $code,
        public readonly string $message,
        public readonly ?string $path = null,
        /** 给模型看的修正建议，回灌修正时会拼进提示词 */
        public readonly ?string $hint = null,
    ) {}

    public static function error(string $code, string $message, ?string $path = null, ?string $hint = null): self
    {
        return new self(self::ERROR, $code, $message, $path, $hint);
    }

    public static function warning(string $code, string $message, ?string $path = null): self
    {
        return new self(self::WARNING, $code, $message, $path);
    }

    public static function info(string $code, string $message, ?string $path = null): self
    {
        return new self(self::INFO, $code, $message, $path);
    }

    public function isError(): bool
    {
        return $this->level === self::ERROR;
    }

    public function toArray(): array
    {
        return array_filter([
            'level' => $this->level,
            'code' => $this->code,
            'message' => $this->message,
            'path' => $this->path,
            'hint' => $this->hint,
        ], fn ($v): bool => $v !== null);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            level: (string) ($data['level'] ?? self::ERROR),
            code: (string) ($data['code'] ?? 'unknown'),
            message: (string) ($data['message'] ?? ''),
            path: isset($data['path']) ? (string) $data['path'] : null,
            hint: isset($data['hint']) ? (string) $data['hint'] : null,
        );
    }
}
