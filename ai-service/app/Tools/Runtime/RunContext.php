<?php

namespace App\Tools\Runtime;

/** 一次运行的「谁、在哪、为什么」 */
final class RunContext
{
    /**
     * @param  array<string, mixed>  $form  表单上下文：system_key / system_name / column_key / column_name / form_name / record_id / field_id
     */
    public function __construct(
        public readonly int $companyId,
        public readonly int $userId,
        public readonly string $kind = 'run',
        public readonly array $form = [],
    ) {}

    public function systemKey(): string
    {
        return trim((string) ($this->form['system_key'] ?? ''));
    }

    public function columnKey(): string
    {
        return trim((string) ($this->form['column_key'] ?? ''));
    }

    /** 写进运行记录的精简上下文（不含记录内容） */
    public function toStored(): array
    {
        $keep = ['system_key', 'system_name', 'column_key', 'column_name', 'form_name', 'record_id', 'field_id', 'binding_id', 'trigger', 'batch_id', 'fingerprint', 'settled'];
        $out = [];
        foreach ($keep as $k) {
            if (isset($this->form[$k]) && is_scalar($this->form[$k])) {
                $out[$k] = $this->form[$k];
            }
        }

        return $out;
    }
}
