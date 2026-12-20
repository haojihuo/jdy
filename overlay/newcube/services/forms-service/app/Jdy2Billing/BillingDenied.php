<?php

namespace App\Jdy2Billing;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：billing 拒绝了这次操作。
 *
 * 由 Laravel 的异常处理调用 render()，把 billing 的 HTTP 状态和 body 原样回给调用方（契约 §5.1：
 * 各服务不要包成 500 或自己的码）。网关对这几个上游服务是原样转发状态码和 body 的，前端统一认 code。
 *
 * 故意继承 Exception 而不是 RuntimeException：上游控制器普遍 `catch (RuntimeException)` 转成 503
 * （成员、系统、表单接口都是），继承它就会被吞掉变成 503。
 */
class BillingDenied extends Exception
{
    /** 契约 §5.1：错误码 → HTTP 状态 */
    public const STATUS_BY_CODE = [
        'QUOTA_EXCEEDED' => 402,
        'INSUFFICIENT_BALANCE' => 402,
        'FEATURE_NOT_IN_PLAN' => 403,
        'FINANCE_FORBIDDEN' => 403,
        'CONCURRENCY_LIMIT' => 409,
        'BILLING_UNAVAILABLE' => 503,
    ];

    private const DEFAULT_MESSAGES = [
        'QUOTA_EXCEEDED' => '额度不足，请升级套餐或购买资源包',
        'INSUFFICIENT_BALANCE' => '余额不足，请充值',
        'FEATURE_NOT_IN_PLAN' => '当前套餐未开通该功能',
        'CONCURRENCY_LIMIT' => '同时进行的任务已达上限，请稍后再试',
    ];

    /**
     * @param  array<string, mixed>  $body  billing 返回的完整 body（{code, message, data}）
     */
    public function __construct(public readonly int $status, public readonly array $body)
    {
        parent::__construct((string) ($body['message'] ?? $body['code'] ?? 'billing denied'), $status);
    }

    /**
     * /check 返回 200 + {allowed:false, reason_code, ...§5.1 的 data} 时，按 §5.1 拼成拒绝的 body。
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromCheck(array $data): self
    {
        $code = (string) ($data['reason_code'] ?? $data['code'] ?? 'QUOTA_EXCEEDED');
        if (! isset(self::STATUS_BY_CODE[$code])) {
            $code = 'QUOTA_EXCEEDED';
        }
        $message = (string) ($data['message'] ?? self::DEFAULT_MESSAGES[$code] ?? $code);
        unset($data['allowed'], $data['reason_code'], $data['code'], $data['message']);

        return new self(self::STATUS_BY_CODE[$code], ['code' => $code, 'message' => $message, 'data' => $data]);
    }

    /** 本地拼一个 §5.1 的拒绝（只在 billing 已经明确说「不行」、但没给 body 时用）。 */
    public static function make(string $code, array $data = []): self
    {
        return self::fromCheck(['reason_code' => $code] + $data);
    }

    public function render(): JsonResponse
    {
        return response()->json($this->body, $this->status);
    }

    /** 业务拒绝，不进错误日志 */
    public function report(): void {}
}
