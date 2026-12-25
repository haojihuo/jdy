<?php

namespace App\Domain\Composer;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** 这次艾特不能收：回 422 和一句人话，消息不会发出去 */
final class MentionRejected extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, private readonly array $extra = [], private readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra, $this->status);
    }
}
