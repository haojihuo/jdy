<?php

namespace App\Support\Jdy2\Delegation;

use RuntimeException;

/** 影子成员冲突（已是正式成员、目标类型不符） */
final class DelegateMemberConflict extends RuntimeException
{
    /** @param array<string, mixed> $context 回给调用方的补充信息（W3：冲突的 user_ids） */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
