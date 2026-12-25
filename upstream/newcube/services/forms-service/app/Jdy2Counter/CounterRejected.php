<?php

namespace App\Jdy2Counter;

use Illuminate\Http\JsonResponse;

/** jdy2 overlay 新增文件：加减没通过，这张单不能存。message 是给填表人看的完整一句话。 */
final class CounterRejected extends \RuntimeException
{
    public const NOT_ENOUGH = 'COUNTER_NOT_ENOUGH';

    public const INVALID_AMOUNT = 'COUNTER_INVALID_AMOUNT';

    public const TARGET_INVALID = 'COUNTER_TARGET_INVALID';

    public const BUSY = 'COUNTER_BUSY';

    public const PAUSED = 'COUNTER_PAUSED';

    public const CONFLICT = 'COUNTER_CONFLICT';

    public const SHARE = 'COUNTER_SHARE';

    /** 单子已经存好，加减稍后由恢复任务补上 */
    public const LATE = 'COUNTER_LATE';

    /** @param list<array<string, mixed>> $errors */
    public function __construct(public readonly string $reason, string $message, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function busy(): self
    {
        return new self(self::BUSY, '现在提交的人较多，请再点一次');
    }

    public function status(): int
    {
        return match ($this->reason) {
            self::BUSY, self::CONFLICT => 409,
            self::PAUSED, self::LATE => 503,
            default => 422,
        };
    }

    public function toResponse(): JsonResponse
    {
        return response()->json(['code' => $this->reason, 'message' => $this->getMessage()] + ($this->errors === [] ? [] : ['errors' => $this->errors]), $this->status());
    }
}
