<?php

namespace App\Domain\CubeBuild;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** AI 搭建的业务错误。message 直接给用户看：说清原因和下一步。 */
class CubeError extends RuntimeException
{
    /** @param array<string, mixed> $extra 一并放进回包的内容 */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra, $this->status);
    }

    /** 业务错误不进异常日志 */
    public function report(): bool
    {
        return true;
    }

    public static function disabled(): self
    {
        return new self('CUBE_DISABLED', 'AI 搭建还没有开放。', 404);
    }

    public static function notFound(string $what = '这个系统'): self
    {
        return new self('CUBE_NOT_FOUND', '没有找到'.$what.'，可能已经被删除，请刷新后再试。', 404);
    }

    public static function forbidden(string $message = '您没有搭建这个系统的权限，请联系企业超级管理员。'): self
    {
        return new self('CUBE_FORBIDDEN', $message, 403);
    }

    public static function checkFailed(): self
    {
        return new self('CUBE_CHECK_FAILED', '暂时查不到系统的最新情况，什么都没有改动，请稍后再试。', 503);
    }

    public static function leaseLost(): self
    {
        return new self('CUBE_LEASE_LOST', 'AI 搭建已经转到别的页面，这个页面停下了。要在这里继续，请点「在这里继续」。');
    }

    public static function runState(string $message): self
    {
        return new self('CUBE_RUN_STATE', $message);
    }

    public static function step(string $message): self
    {
        return new self('CUBE_STEP_INVALID', $message, 422);
    }

    public static function stale(string $message): self
    {
        return new self('CUBE_BASE_STALE', $message);
    }
}
