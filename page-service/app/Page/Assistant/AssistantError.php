<?php

namespace App\Page\Assistant;

use RuntimeException;

/** 助手接口要回给调用方的错（docs/assistant-api.md §1 的错误表）。 */
final class AssistantError extends RuntimeException
{
    /** @param  array<string, mixed>|null  $data  有就原样放进回包的 data（契约 §5.1 的计费错误要带） */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status, public readonly ?array $data = null)
    {
        parent::__construct($message);
    }
}
