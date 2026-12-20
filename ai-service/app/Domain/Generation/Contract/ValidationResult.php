<?php

namespace App\Domain\Generation\Contract;

class ValidationResult
{
    /** @param array<int, ValidationIssue> $issues */
    public function __construct(private array $issues = []) {}

    public static function ok(): self
    {
        return new self;
    }

    public function add(ValidationIssue $issue): self
    {
        $this->issues[] = $issue;

        return $this;
    }

    /** @param array<int, ValidationIssue> $issues */
    public function addAll(array $issues): self
    {
        foreach ($issues as $issue) {
            $this->issues[] = $issue;
        }

        return $this;
    }

    /** 合并 FieldNormalizer 产出的 notes（结构是 level/code/message） */
    public function addNotes(array $notes): self
    {
        foreach ($notes as $note) {
            if (is_array($note)) {
                $this->issues[] = ValidationIssue::fromArray($note);
            }
        }

        return $this;
    }

    public function merge(self $other): self
    {
        return $this->addAll($other->issues);
    }

    /** @return array<int, ValidationIssue> */
    public function issues(): array
    {
        return $this->issues;
    }

    /** @return array<int, ValidationIssue> */
    public function errors(): array
    {
        return array_values(array_filter($this->issues, fn (ValidationIssue $i): bool => $i->isError()));
    }

    public function passed(): bool
    {
        return $this->errors() === [];
    }

    public function counts(): array
    {
        $counts = [ValidationIssue::ERROR => 0, ValidationIssue::WARNING => 0, ValidationIssue::INFO => 0];

        foreach ($this->issues as $issue) {
            $counts[$issue->level] = ($counts[$issue->level] ?? 0) + 1;
        }

        return [
            'error' => $counts[ValidationIssue::ERROR],
            'warning' => $counts[ValidationIssue::WARNING],
            'info' => $counts[ValidationIssue::INFO],
        ];
    }

    public function toArray(): array
    {
        return [
            'passed' => $this->passed(),
            'counts' => $this->counts(),
            'issues' => array_map(fn (ValidationIssue $i): array => $i->toArray(), $this->issues),
        ];
    }

    /**
     * 把错误整理成给模型看的修正指令。只带 error，warning 不值得再烧一轮。
     */
    public function toRepairInstruction(): string
    {
        $lines = ['你上一次的输出存在以下错误，请逐条修正后重新输出完整 JSON（不要只输出差异部分）：'];

        foreach ($this->errors() as $index => $issue) {
            $line = ($index + 1).'. ';

            if ($issue->path !== null) {
                $line .= "[{$issue->path}] ";
            }

            $line .= $issue->message;

            if ($issue->hint !== null) {
                $line .= '（修正方式：'.$issue->hint.'）';
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }
}
