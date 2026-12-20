<?php

namespace App\Modules\Coop\Support;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * D 包业务错误。码与 HTTP 状态照契约 §2。
 *
 * 为什么自带 render()：异常渲染注册在 A 的 bootstrap/app.php，D 不能改那个文件；
 * Laravel 的异常处理器会优先调用异常自己的 render()，这样不管 A 怎么配置，都能输出统一的 {code, message, data}。
 */
class CoopException extends RuntimeException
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

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage(), 'data' => $this->data], $this->status, [], JSON_UNESCAPED_UNICODE);
    }

    /** 业务拒绝不按错误上报（返回 true = 已处理，不进默认日志） */
    public function report(): bool
    {
        return $this->status < 500;
    }

    public static function notFound(string $msg = '记录不存在'): self
    {
        return new self('NOT_FOUND', $msg, 404);
    }

    public static function notPartner(): self
    {
        return new self('PARTNER_NOT_FOUND', '当前企业不是合作伙伴', 404);
    }

    /** @param list<string> $flags */
    public static function capability(string $cap, ?int $membershipId = null, array $flags = []): self
    {
        return new self('CAPABILITY_DENIED', '当前伙伴身份没有这项能力，或已被限制', 403, ['capability' => $cap, 'membership_id' => $membershipId, 'flags' => $flags]);
    }

    public static function staff(string $msg = '企业内权限不够，请联系超管或合作管理员'): self
    {
        return new self('STAFF_FORBIDDEN', $msg, 403);
    }

    public static function platformOnly(): self
    {
        return new self('PLATFORM_ONLY', '仅平台管理员可操作', 403);
    }

    public static function quota(string $key, string $name, int $limit, int $used): self
    {
        return new self('PARTNER_QUOTA_EXCEEDED', $name.'已达上限', 402, ['key' => $key, 'name' => $name, 'limit' => $limit, 'used' => $used]);
    }

    /** @param list<string> $allowed */
    public static function state(string $state, array $allowed, string $msg = '当前状态不允许此操作'): self
    {
        return new self('STATE_CONFLICT', $msg, 409, ['state' => $state, 'allowed' => $allowed]);
    }

    public static function duplicate(string $msg = '重复提交'): self
    {
        return new self('DUPLICATE', $msg, 409);
    }

    /** @param array<string, list<string>> $errors */
    public static function invalid(array $errors, string $msg = '请求参数不符合要求'): self
    {
        return new self('VALIDATION_FAILED', $msg, 422, ['errors' => $errors]);
    }

    /** 规则类拒绝（冷却期、拉黑、对方不接收等），用 409 + 具体原因码放在 data.reason，前端按 reason 出文案 */
    public static function rule(string $reason, string $msg, array $extra = []): self
    {
        return new self('STATE_CONFLICT', $msg, 409, ['reason' => $reason] + $extra);
    }

    public static function upstream(string $service): self
    {
        return new self('UPSTREAM_UNAVAILABLE', '依赖服务暂不可用', 503, ['service' => $service]);
    }
}
