<?php

namespace App\Modules\Flow\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * B 包（流程 + 门槛）的业务错误。错误码与 HTTP 状态按契约 §2 的表。
 * 自带 render()：不依赖 A 在 bootstrap/app.php 里登记渲染器，Laravel 会优先调用异常自己的 render()。
 */
class FlowException extends RuntimeException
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

    public function render(Request $request): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage(), 'data' => $this->data], $this->status, [], JSON_UNESCAPED_UNICODE);
    }

    /** 业务拒绝不按错误带堆栈记日志，只记一行 info */
    public function report(): bool
    {
        if ($this->status >= 500) {
            return false; // 交给默认上报
        }
        Log::info('partner.flow.rejected', ['code' => $this->errorCode, 'status' => $this->status, 'message' => $this->getMessage()]);

        return true;
    }

    public static function notFound(string $message = '资源不存在'): self
    {
        return new self('NOT_FOUND', $message, 404);
    }

    public static function partnerNotFound(string $message = '当前企业还不是合作伙伴'): self
    {
        return new self('PARTNER_NOT_FOUND', $message, 404);
    }

    /** @param list<string> $allowed */
    public static function state(string $state, array $allowed, string $message = '当前状态不允许这个操作', array $extra = []): self
    {
        return new self('STATE_CONFLICT', $message, 409, ['state' => $state, 'allowed' => $allowed] + $extra);
    }

    public static function staffForbidden(string $message = '企业内权限不够：需要超级管理员或伙伴事务管理员'): self
    {
        return new self('STAFF_FORBIDDEN', $message, 403);
    }

    public static function platformOnly(): self
    {
        return new self('PLATFORM_ONLY', '只有平台管理员可以操作', 403);
    }

    /** @param list<array<string, mixed>> $items */
    public static function eligibility(array $items): self
    {
        return new self('ELIGIBILITY_NOT_MET', '还不满足申请条件', 412, ['items' => $items]);
    }

    public static function duplicate(string $message = '重复提交'): self
    {
        return new self('DUPLICATE', $message, 409);
    }

    /** @param array<string, list<string>> $errors */
    public static function invalid(array $errors, string $message = '请求参数不完整或格式不对'): self
    {
        return new self('VALIDATION_FAILED', $message, 422, ['errors' => $errors]);
    }

    public static function dualReview(): self
    {
        return new self('DUAL_REVIEW_REQUIRED', '发起人与复核人不能是同一个人', 409);
    }

    public static function upstream(string $service, string $message = '依赖的服务暂时不可用'): self
    {
        return new self('UPSTREAM_UNAVAILABLE', $message, 503, ['service' => $service]);
    }
}
