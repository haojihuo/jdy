<?php

namespace App\Support\Billing;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Exception;

/**
 * billing-service 拒绝了这次操作（契约 §5.1：402 QUOTA_EXCEEDED / INSUFFICIENT_BALANCE、403 FEATURE_NOT_IN_PLAN、
 * 409 CONCURRENCY_LIMIT），或者大任务碰上 billing 不可用（503 BILLING_UNAVAILABLE，D11）。
 *
 * 契约要求「原样」透给前端：HTTP 状态和 body 都不改，前端的统一「额度不足」对话框认的就是这几个码。
 * 所以这里存的是 billing 回来的整个 body；自带 render()，Laravel 的异常处理会先调它（早于 withExceptions 里的回调），
 * 各服务不用再单独登记渲染方式。
 * 继承 Exception 而不是 RuntimeException：业务代码里常见 catch (RuntimeException) 把错误转成 422，会把这个吞掉。
 */
final class BillingDenied extends Exception
{
    /** @param  array<string, mixed>  $body  billing 回来的原文（{code, message, data}） */
    public function __construct(public readonly int $status, public readonly array $body)
    {
        parent::__construct((string) ($body['message'] ?? $body['code'] ?? 'billing denied'));
    }

    public function errorCode(): string
    {
        return (string) ($this->body['code'] ?? 'BILLING_DENIED');
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return is_array($this->body['data'] ?? null) ? $this->body['data'] : [];
    }

    /** 大任务碰上 billing 不可用（D11）：本服务自己拒，码和 billing 约定的一致 */
    public static function unavailable(): self
    {
        return new self(503, [
            'code' => 'BILLING_UNAVAILABLE',
            'message' => '计费服务暂时不可用，这类较大的任务先不能开始，请稍后再试。',
            'data' => null,
        ]);
    }

    /**
     * 本地按权益快照就能判定「额度不够」时，造一个和 billing 一样形状的 402（不必为了拿报文再打一次 billing）。
     *
     * @param  array<string, mixed>  $meter  快照里这个计量项（{type, limit, used, unit, name?}）
     */
    public static function quotaExceeded(string $key, array $meter, float $need, bool $canOverage = false): self
    {
        $name = (string) ($meter['name'] ?? $key);

        return new self(402, [
            'code' => 'QUOTA_EXCEEDED',
            'message' => "「{$name}」额度不足，请升级套餐或购买资源包。",
            'data' => [
                'meter' => $key,
                'name' => $name,
                'limit' => $meter['limit'] ?? null,
                'used' => $meter['used'] ?? null,
                'need' => $need,
                'unit' => $meter['unit'] ?? null,
                'can_overage' => $canOverage,
                'upgrade_to' => $meter['upgrade_to'] ?? null,
            ],
        ]);
    }

    /** 快照里功能是关着的、billing 又问不到时：本地造 403（形状同契约） */
    public static function featureOff(string $feature): self
    {
        return new self(403, [
            'code' => 'FEATURE_NOT_IN_PLAN',
            'message' => '当前套餐不包含这个功能，请升级套餐。',
            'data' => ['feature' => $feature, 'name' => $feature, 'upgrade_to' => null],
        ]);
    }

    public function toResponse(): JsonResponse
    {
        return response()->json($this->body, $this->status);
    }

    /** Laravel 异常处理器发现异常自带 render() 就直接用它 */
    public function render(Request $request): JsonResponse
    {
        return $this->toResponse();
    }
}
