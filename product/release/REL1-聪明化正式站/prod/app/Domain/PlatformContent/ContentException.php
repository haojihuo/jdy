<?php

namespace App\Domain\PlatformContent;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** 平台内容库的业务错误：{code, message[, data]}，与通用双审组件约定的错误体同形 */
final class ContentException extends RuntimeException
{
    /** @param array<string, mixed> $data */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $data = [])
    {
        parent::__construct($message);
    }

    public function toResponse(): JsonResponse
    {
        $body = ['code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->data !== []) {
            $body['data'] = $this->data;
        }

        return response()->json($body, $this->status);
    }
}
