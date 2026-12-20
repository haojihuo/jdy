<?php

namespace App\Support;

use RuntimeException;

/**
 * 业务错误：带契约 §2 的错误码、HTTP 状态和 data，由 bootstrap/app.php 统一渲染成 {code, message, data}。
 * 各模块都用它抛错（不要自己拼 JSON），前端 useMarketError 按 code 统一弹窗。
 */
class MarketException extends RuntimeException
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

    public static function featureDisabled(string $feature): self
    {
        return new self('FEATURE_DISABLED', '功能暂未开放', 403, ['feature' => $feature]);
    }

    public static function delegateForbidden(): self
    {
        return new self('DELEGATE_FORBIDDEN', '委托会话不能在应用市场购买、安装或退款，请用本企业账号操作', 403);
    }

    public static function platformOnly(): self
    {
        return new self('PLATFORM_ONLY', '只有平台管理员能访问', 403);
    }

    public static function staffForbidden(string $message = '企业内权限不够'): self
    {
        return new self('STAFF_FORBIDDEN', $message, 403);
    }

    public static function productNotFound(): self
    {
        return new self('PRODUCT_NOT_FOUND', '商品不存在或已下架', 404);
    }

    public static function licenseNotFound(): self
    {
        return new self('LICENSE_NOT_FOUND', '授权不存在', 404);
    }

    public static function orderNotFound(): self
    {
        return new self('ORDER_NOT_FOUND', '订单不存在', 404);
    }

    public static function notFound(string $message = '资源不存在'): self
    {
        return new self('NOT_FOUND', $message, 404);
    }

    /** @param list<string> $allowed */
    public static function stateConflict(string $state, array $allowed, string $message = '当前状态不允许这个操作'): self
    {
        return new self('STATE_CONFLICT', $message, 409, ['state' => $state, 'allowed' => array_values($allowed)]);
    }

    public static function duplicate(string $message = '重复提交'): self
    {
        return new self('DUPLICATE', $message, 409);
    }

    public static function dualReviewRequired(): self
    {
        return new self('DUAL_REVIEW_REQUIRED', '发起人和审核人不能是同一个人', 409);
    }

    /** @param array<string, list<string>> $errors */
    public static function validation(array $errors, string $message = '请求参数不对'): self
    {
        return new self('VALIDATION_FAILED', $message, 422, ['errors' => $errors]);
    }

    public static function upstream(string $service, string $message = '依赖的服务暂时不可用，请稍后再试'): self
    {
        return new self('UPSTREAM_UNAVAILABLE', $message, 503, ['service' => $service]);
    }

    public static function alreadyOwned(int $licenseId): self
    {
        return new self('ALREADY_OWNED', '已拥有有效授权，可直接去安装', 409, ['license_id' => $licenseId]);
    }

    public static function priceChanged(array $diff): self
    {
        return new self('PRICE_CHANGED', '价格或校验结果有变化，请确认后重新提交', 409, ['diff' => $diff]);
    }

    public static function seatLimit(int $seats, int $assigned): self
    {
        return new self('SEAT_LIMIT', '席位已满', 409, ['seats' => $seats, 'assigned' => $assigned]);
    }

    public static function installInProgress(int|string $taskId): self
    {
        return new self('INSTALL_IN_PROGRESS', '已有安装任务在进行', 409, ['task_id' => $taskId]);
    }

    /** @param list<array<string, mixed>> $items */
    public static function precheckFailed(array $items): self
    {
        return new self('INSTALL_PRECHECK_FAILED', '安装预检没通过', 412, ['items' => $items]);
    }

    public static function serviceStandaloneDisabled(): self
    {
        return new self('SERVICE_STANDALONE_DISABLED', '服务商品暂时只能随软服一体组合购买', 409);
    }

    /** 定价阻断码（M2 §4.4）：data = {field, allowed, trace} */
    public static function pricing(string $code, string $message, ?string $field = null, mixed $allowed = null, array $trace = []): self
    {
        return new self($code, $message, 422, ['field' => $field, 'allowed' => $allowed, 'trace' => $trace]);
    }
}
