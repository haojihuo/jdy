<?php

namespace App\Billing\Support;

use RuntimeException;

/**
 * 业务错误：带契约 §5.1 的错误码、HTTP 状态和 data。由 bootstrap/app.php 统一渲染成 {code, message, data}。
 * 各服务会把这里的 HTTP 状态和 body 原样透给前端，所以码和状态不能随便改。
 */
class BillingException extends RuntimeException
{
    /** @param array<string, mixed>|null $data */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }

    /** @param array<string, mixed> $data */
    public static function quotaExceeded(array $data): self
    {
        return new self('QUOTA_EXCEEDED', '额度不足', 402, $data);
    }

    public static function insufficientBalance(int $needCents, int $balanceCents): self
    {
        return new self('INSUFFICIENT_BALANCE', '余额不足', 402, ['need_cents' => $needCents, 'balance_cents' => $balanceCents]);
    }

    /** @param array<string, mixed> $data */
    public static function featureNotInPlan(array $data): self
    {
        return new self('FEATURE_NOT_IN_PLAN', '当前版本没有开通这个功能', 403, $data);
    }

    public static function financeForbidden(string $message = '没有财务权限'): self
    {
        return new self('FINANCE_FORBIDDEN', $message, 403);
    }

    public static function concurrencyLimit(string $meter, int $limit): self
    {
        return new self('CONCURRENCY_LIMIT', '同时运行的任务已到上限', 409, ['meter' => $meter, 'limit' => $limit]);
    }

    public static function channelNotEnabled(string $channel): self
    {
        return new self('CHANNEL_NOT_ENABLED', '这种付款方式现在不能用，请换一种付款方式', 400, ['channel' => $channel]);
    }

    public static function notFound(string $message = '资源不存在'): self
    {
        return new self('NOT_FOUND', $message, 404);
    }

    /** @param array<string, mixed>|null $data */
    public static function conflict(string $code, string $message, ?array $data = null): self
    {
        return new self($code, $message, 409, $data);
    }

    /** @param array<string, mixed>|null $data */
    public static function invalid(string $code, string $message, ?array $data = null): self
    {
        return new self($code, $message, 422, $data);
    }
}
