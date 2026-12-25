<?php

namespace App\Support\Jdy2;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §4.2）：系统已关闭 / 已删除，单据不能新增、修改、删除。
 * 页面填单、导入、单据转换、回写、自动加减、二维码、AI 写入最后都走到同一组写入口，在那里挡一次就够。
 * 带自己的响应（409 SYSTEM_CLOSED / SYSTEM_DELETED）：外层没有专门接的，框架按它回，不会变成 500。
 */
final class SystemShut extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function assertWritable(string $conn, int $systemId): void
    {
        if ($systemId > 0 && ($why = SystemState::why($conn, $systemId)) !== null) {
            throw new self($why === SystemState::GONE_MESSAGE ? 'SYSTEM_DELETED' : 'SYSTEM_CLOSED', $why);
        }
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()], 409, [], JSON_UNESCAPED_UNICODE);
    }

    /** 业务拒绝，不进错误日志 */
    public function report(): bool
    {
        return true;
    }
}
