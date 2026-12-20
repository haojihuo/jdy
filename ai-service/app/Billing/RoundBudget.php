<?php

namespace App\Billing;

/**
 * 一轮 AI 动作（在一次请求里同步跑完，例如问数的一问一答）的点数预算（RT4-2）。
 *
 * 门禁按「一轮可能用到的点数」预占（granted），这一轮每次调模型前看剩下的够不够下一次调用：
 * 不够就再补占，补不到就停（QuotaGuard）；请求结束把这一轮占着、没用完的全部退回（QuotaService::finishRound）。
 * 这样同时进来的几轮，各自的真实用量都落在自己占住的点数里，加起来超不过余额。
 *
 * 预占记在企业的预占池里（QuotaReservations），这里只记这一轮自己放的那几笔的编号（holds），
 * 记账冲预占时先冲自己的（UsageRecorder），结束时按编号撤，不会撤到别人正在用的。
 */
final class RoundBudget
{
    /** @var list<string> 这一轮放进预占池的条目编号（门禁那一笔 + 补占的） */
    public array $holds = [];

    public float $spent = 0.0;

    /** 这一轮里最贵的一次模型调用（点） */
    public float $peak = 0.0;

    public bool $finished = false;

    /**
     * 下一次模型调用最多能花多少点（RT4-2 复测）：调用方按「这次发出去的内容 + 最多输出多少 token」算好放这里。
     * 有这个数就按它补占（真的上限，一次调用花不出比它更多），没有才按下面的经验值估。
     */
    public ?float $nextCallCap = null;

    public function __construct(
        public readonly int $companyId,
        public readonly int $userId,
        public readonly string $scene,
        public float $granted,
        public readonly float $perCall,
    ) {}

    public function hold(?string $id): void
    {
        if ($id !== null && $id !== '') {
            $this->holds[] = $id;
        }
    }

    public function spend(float $points): void
    {
        $points = max(0.0, $points);
        $this->spent += $points;
        $this->peak = max($this->peak, $points);
    }

    /** 下一次调用至少要留出多少点：调用方给了上限就按上限；否则按配置的单次用量和这一轮最贵一次的 1.5 倍（对话越往后越长），取大 */
    public function nextCallNeed(): float
    {
        if ($this->nextCallCap !== null) {
            return max(0.0, $this->nextCallCap);
        }

        return max($this->perCall, $this->peak * 1.5);
    }

    public function left(): float
    {
        return $this->granted - $this->spent;
    }
}
