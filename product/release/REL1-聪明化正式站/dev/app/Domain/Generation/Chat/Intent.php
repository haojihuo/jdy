<?php

namespace App\Domain\Generation\Chat;

final class Intent
{
    public const QUICK_EDIT = 'quick_edit';

    public const PROPOSAL = 'proposal_needed';

    public const QUESTION = 'question';

    public const CLARIFY = 'clarify_needed';

    /** 管生成规则（加 / 改 / 停用 / 删除） */
    public const RULE = 'rule';

    /** 动业务数据或演示数据（不是改系统结构） */
    public const DATA = 'data';

    /** 记住 / 忘掉一条偏好 */
    public const MEMORY = 'memory';

    /** 「行吧先这样」：桌上没有要确认的东西，只是表个态。只由规则给出，回一句话，不改任何东西 */
    public const ACK = 'ack';

    /** 「撤回」「改回去」「退回上一步」：回到最近一次 AI 改动之前的那一版。只由规则给出，不调模型 */
    public const UNDO = 'undo';

    /** 这几类只出确认卡，由 ActionChat 处理 */
    public const ACTIONS = [self::RULE, self::DATA, self::MEMORY];

    public const ALL = [self::QUICK_EDIT, self::PROPOSAL, self::QUESTION, self::CLARIFY, self::RULE, self::DATA, self::MEMORY];

    public function __construct(
        public readonly string $kind,
        public readonly float $confidence,
        public readonly string $reason,
        public readonly string $reply = '',
        public readonly string $source = 'model',
    ) {}

    public function is(string $kind): bool
    {
        return $this->kind === $kind;
    }

    /** 交给 ActionChat 出确认卡的那几类 */
    public function isAction(): bool
    {
        return in_array($this->kind, self::ACTIONS, true);
    }

    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'confidence' => $this->confidence,
            'reason' => $this->reason,
            'source' => $this->source,
        ];
    }
}
