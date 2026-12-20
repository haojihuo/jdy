<?php

namespace App\Support;

use RuntimeException;

/**
 * 业务错误：带契约 §2 的错误码、HTTP 状态和 data，由 bootstrap/app.php 统一渲染成 {code, message, data}。
 * 各模块都用它抛错（不要自己拼 JSON），这样网关和前端 usePartnerError 能统一处理。
 */
class PartnerException extends RuntimeException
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

    public static function notFound(string $message = '当前企业不是合作伙伴，或身份不存在'): self
    {
        return new self('PARTNER_NOT_FOUND', $message, 404);
    }

    /** @param list<string> $flags */
    public static function capabilityDenied(string $capability, ?int $membershipId = null, array $flags = [], string $message = '当前身份没有这项能力'): self
    {
        return new self('CAPABILITY_DENIED', $message, 403, array_filter(['capability' => $capability, 'membership_id' => $membershipId, 'flags' => $flags], static fn ($v) => $v !== null));
    }

    public static function staffForbidden(string $message = '企业内权限不够'): self
    {
        return new self('STAFF_FORBIDDEN', $message, 403);
    }

    public static function platformOnly(): self
    {
        return new self('PLATFORM_ONLY', '只有平台管理员能访问', 403);
    }

    public static function quotaExceeded(string $key, string $name, int $limit, int $used): self
    {
        return new self('PARTNER_QUOTA_EXCEEDED', '伙伴权益「'.$name.'」已用完', 402, ['key' => $key, 'name' => $name, 'limit' => $limit, 'used' => $used]);
    }

    /** @param list<string> $allowed */
    public static function stateConflict(string $state, array $allowed, string $message = '当前状态不允许这个操作'): self
    {
        return new self('STATE_CONFLICT', $message, 409, ['state' => $state, 'allowed' => array_values($allowed)]);
    }

    /** @param list<array<string, mixed>> $items */
    public static function eligibilityNotMet(array $items): self
    {
        return new self('ELIGIBILITY_NOT_MET', '还不满足申请条件', 412, ['items' => $items]);
    }

    public static function duplicate(string $message = '重复提交'): self
    {
        return new self('DUPLICATE', $message, 409);
    }

    /** @param array<string, list<string>> $errors */
    public static function validation(array $errors, string $message = '请求参数不对'): self
    {
        return new self('VALIDATION_FAILED', $message, 422, ['errors' => $errors]);
    }

    public static function dualReviewRequired(): self
    {
        return new self('DUAL_REVIEW_REQUIRED', '发起人和审核人不能是同一个人', 409);
    }

    public static function featureDisabled(string $feature): self
    {
        return new self('FEATURE_DISABLED', '功能暂未开放', 403, ['feature' => $feature]);
    }

    public static function upstream(string $service, string $message = '依赖的服务暂时不可用'): self
    {
        return new self('UPSTREAM_UNAVAILABLE', $message, 503, ['service' => $service]);
    }
}
