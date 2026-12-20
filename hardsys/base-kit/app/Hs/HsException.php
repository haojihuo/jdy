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

    /** 平台公共能力（站内信 / 审批）还没接上：业务代码应容错（记日志、提示「稍后在平台里处理」），不要让主流程失败 */
    public static function notImplemented(string $message = '这项平台能力尚未开通'): self
    {
        return new self('HS_NOT_IMPLEMENTED', $message, 501);
    }

    public function isNotImplemented(): bool
    {
        return $this->errorCode === 'HS_NOT_IMPLEMENTED';
    }
}
