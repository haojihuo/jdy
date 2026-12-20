<?php

namespace App\Billing;

use RuntimeException;

/** 额度不够：错误体与 ai-service 的 QuotaException 同形（code / message / quota），前端 ai-quota.ts 直接认。 */
final class QuotaDenied extends RuntimeException
{
    /** @param array<string, mixed> $summary */
    private function __construct(public readonly string $errorCode, string $message, public readonly int $status, public readonly array $summary)
    {
        parent::__construct($message);
    }

    /** @param array<string, mixed> $summary */
    public static function notInPlan(array $summary): self
    {
        return new self('AI_NOT_IN_PLAN', '当前套餐不包含 AI 能力，写死系统需要 AI 额度', 403, $summary);
    }

    /** @param array<string, mixed> $summary */
    public static function exceeded(array $summary, float $need, string $actionLabel): self
    {
        $remaining = (float) ($summary['remaining'] ?? 0);
        $msg = $remaining <= 0
            ? '本月 AI 额度已用完'
            : sprintf('本月 AI 额度剩余 %s 点，不够开始「%s」（至少需要 %s 点）', self::fmt($remaining), $actionLabel, self::fmt($need));

        return new self('AI_QUOTA_EXCEEDED', $msg, 409, $summary);
    }

    /** @return array<string, mixed> */
    public function toResponse(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage(), 'quota' => $this->summary];
    }

    private static function fmt(float $v): string
    {
        return $v >= 100 ? (string) round($v) : (string) round($v, 1);
    }
}
