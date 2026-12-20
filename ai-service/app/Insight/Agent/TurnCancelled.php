<?php

namespace App\Insight\Agent;

use App\Infrastructure\DeepSeek\TokenUsage;

/**
 * 用户点了「停止」（或浏览器断开）：Agent 在下一个检查点抛出它，带上已经产生的部分结果，
 * 由 InsightService 落成 status=cancelled 的轮次。
 */
class TurnCancelled extends \RuntimeException
{
    /** @var list<array<string, mixed>> */
    public array $steps = [];

    public string $partialAnswer = '';

    public string $reasoning = '';

    public ?TokenUsage $usage = null;

    public int $durationMs = 0;

    public function __construct(string $message = '已停止')
    {
        parent::__construct($message);
    }
}
