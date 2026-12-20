<?php

namespace App\Modules\Eligibility\Metrics;

/** 指标取值结果。available=false 时 value 为 null，note 说明原因（企业端显示「暂不可用」）。 */
final class MetricValue
{
    public function __construct(
        public readonly mixed $value,
        public readonly bool $available = true,
        public readonly ?string $note = null,
    ) {}

    public static function of(mixed $v): self
    {
        return new self($v);
    }

    public static function na(string $note = '数据暂不可用'): self
    {
        return new self(null, false, $note);
    }

    /** null → 暂不可用 */
    public static function maybe(mixed $v, string $note = '数据暂不可用'): self
    {
        return $v === null ? self::na($note) : new self($v);
    }

    public function toArray(): array
    {
        return ['value' => $this->value, 'available' => $this->available, 'note' => $this->note];
    }

    public static function fromArray(array $a): self
    {
        return new self($a['value'] ?? null, (bool) ($a['available'] ?? true), $a['note'] ?? null);
    }
}
