<?php

namespace App\Billing;

use RuntimeException;

/**
 * 企业的 AI 额度不让开工。码只用契约 §5.1 的（复核 P2-14）：额度用完、或套餐里没有算力点额度，都是 402 QUOTA_EXCEEDED，
 * data 按 §5.1 给 {meter, name, limit, used, need, unit, can_overage, upgrade_to}，前端统一对话框直接认。
 */
final class QuotaDenied extends RuntimeException
{
    /** @param  array<string, mixed>  $data */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}
