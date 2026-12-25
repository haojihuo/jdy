<?php

namespace App\Survey\Io;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** 导入导出的业务错误：带稳定错误码（契约 product/68 §4），Laravel 会调 render() */
final class IoException extends RuntimeException
{
    /** @param  array<string, mixed>|null  $data */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly ?array $data = null)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()] + ($this->data === null ? [] : ['data' => $this->data]), $this->status);
    }

    /** 预期内的业务错误，不进错误日志 */
    public function report(): bool
    {
        return true;
    }
}
