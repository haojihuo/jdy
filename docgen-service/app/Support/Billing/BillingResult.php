<?php

namespace App\Support\Billing;

/**
 * 一次调 billing 的结果，三种：
 *  - ok：2xx 且 code 为 OK（或没带 code）；data = body.data
 *  - denied：billing 明确拒绝（§5.1 的码），带原文，原样透传
 *  - unavailable：连不上、超时、5xx、口令不对、报文认不出——按 D11 处理（小操作放行记待补账，大任务拒）
 *    status 是 billing 回的 HTTP 状态（连不上为 0）：只有 0 / 5xx / 401 / 403（口令不对，全服务都一样）才算「billing 挂了」、
 *    触发全局的 billing:down；单家企业的 429、参数错 422、幂等键冲突 409 这类只影响这一次调用。
 */
final class BillingResult
{
    /** @param  array<string, mixed>  $data */
    private function __construct(
        public readonly string $kind,
        public readonly array $data = [],
        public readonly ?BillingDenied $denial = null,
        public readonly string $error = '',
        public readonly int $status = 0,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function success(array $data): self
    {
        return new self('ok', $data);
    }

    public static function denied(BillingDenied $denial): self
    {
        return new self('denied', $denial->data(), $denial);
    }

    public static function unavailable(string $error, int $status = 0): self
    {
        return new self('unavailable', [], null, $error, $status);
    }

    public function ok(): bool
    {
        return $this->kind === 'ok';
    }

    public function isDenied(): bool
    {
        return $this->kind === 'denied';
    }

    public function isUnavailable(): bool
    {
        return $this->kind === 'unavailable';
    }

    /** billing 整体不可用（连不上 / 5xx / 口令不对），而不是这一次请求本身有问题 */
    public function isOutage(): bool
    {
        return $this->kind === 'unavailable' && ($this->status === 0 || $this->status >= 500 || in_array($this->status, [401, 403], true));
    }

    /** 409 但不是 §5.1 的 CONCURRENCY_LIMIT：幂等键已经用过（预留已提交 / 已释放），要换新键 */
    public function isKeyConflict(): bool
    {
        return $this->kind === 'unavailable' && $this->status === 409;
    }
}
