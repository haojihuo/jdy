<?php

namespace App\Domain\Actions;

/**
 * 一次还没落库的操作：确认卡要显示什么、确认后按什么参数执行。payload 里的参数都经过程序校验。
 */
final class ActionDraft
{
    public const RISK_NORMAL = 'normal';

    public const RISK_DANGER = 'danger';

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array{key: string, label: string}>  $columns
     * @param  list<array{before?: array<string, string>, after?: array<string, string>}>  $rows
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $title,
        public readonly string $summary,
        public readonly array $payload,
        public readonly array $columns = [],
        public readonly array $rows = [],
        public readonly int $total = 0,
        public readonly array $notes = [],
        public readonly string $risk = self::RISK_NORMAL,
    ) {}
}
