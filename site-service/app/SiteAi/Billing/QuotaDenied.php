<?php

namespace App\SiteAi\Billing;

use RuntimeException;

/** 计费不让开工（多半是点数不够，也可能是别的原因，看 data.reason）：402 QUOTA_EXCEEDED（与 page-service / 前端统一额度对话框同一形状） */
final class QuotaDenied extends RuntimeException
{
    /** @param array<string, mixed> $data */
    public function __construct(string $message, public readonly array $data)
    {
        parent::__construct($message);
    }
}
