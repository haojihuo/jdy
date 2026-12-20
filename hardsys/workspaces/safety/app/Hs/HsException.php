<?php

namespace App\Hs;

use RuntimeException;

/**
 * 业务可预期的错误：带稳定错误码与 HTTP 状态，渲染成 {code, message, ...detail}；不带堆栈。
 * 业务代码抛 HsException::forbidden() / notFound() / conflict() / invalid()。
 */
class HsException extends RuntimeException
{
    /** @param array<string, mixed> $detail */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly array $detail = [],
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message = '没有权限', string $code = 'HS_FORBIDDEN'): self
    {
        return new self($code, $message, 403);
    }

    public static function notFound(string $message = '数据不存在'): self
    {
        return new self('HS_NOT_FOUND', $message, 404);
    }

    public static function conflict(string $message = '数据已被别人修改，请刷新后重试'): self
    {
        return new self('HS_CONFLICT', $message, 409);
    }

    /** @param array<string, mixed> $detail */
    public static function invalid(string $message, array $detail = []): self
    {
        return new self('HS_INVALID', $message, 422, $detail);
    }

    public static function unavailable(string $message = '依赖的服务暂不可用'): self
    {
        return new self('HS_UNAVAILABLE', $message, 503);
    }
}
