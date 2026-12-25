<?php

namespace App\Jdy2Counter;

use App\Jdy2\InstanceWritePolicy;
use App\Jdy2Formula\FieldTree;
use App\Jdy2Rules\FormRuleEngine;
use App\Jdy2Rules\RuleSchema;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;

/** jdy2 overlay 新增文件：设规则时看一张表单：叫什么、是不是流程表单、有哪些字段能用。用的是最新保存的设计。 */
final class CounterForm
{
    /** @var array<string, array<string, mixed>> 编号 => 字段 */
    private array $byId;

    /** @var array<string, true> */
    private array $formulas = [];

    private function __construct(public readonly int $systemId, public readonly int $columnId, public readonly string $name, public readonly bool $isFlow, public readonly array $schema)
    {
        $this->byId = InstanceWritePolicy::byId($schema);
        foreach ((new FieldTree($schema))->byId as $n) {
            $n->isFormula() && $this->formulas[(string) $n->id] = true;
        }
    }

    /** 表单不在了、或者从没保存过设计，返回 null */
    public static function load(int $companyId, int $systemId, int $columnId): ?self
    {
        if ($systemId <= 0 || $columnId <= 0) {
            return null;
        }
        $schema = app(FormRuleEngine::class)->forCompany($companyId)->latestFieldSchema($systemId, $columnId);
        $col = DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table(app(AppObjectNames::class)->columns($systemId))->where('id', $columnId)->whereNull('deleted_at')->first(['name', 'node_type']);
        if ($schema === null || $schema === [] || $col === null) {
            return null;
        }

        return new self($systemId, $columnId, (string) $col->name, (string) $col->node_type === 'flow_form', $schema);
    }

    /** 主表和各明细里能存值的字段 @return array<string, array<string, array<string, mixed>>> 'root' 或明细编号 => [编号 => 字段] */
    public function groups(): array
    {
        $out = ['root' => []];
        foreach ($this->byId as $id => $f) {
            $type = (string) ($f['type'] ?? '');
            if ($type === 'subform') {
                $out[(string) $id] ??= [];
            } elseif (! in_array($type, ['tabs', 'divider', 'query', 'relation_subtable', 'relation_data', 'group', 'grid'], true)) {
                $out[InstanceWritePolicy::ownerSubform($f, $this->byId) ?: 'root'][(string) $id] = $f;
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function field(string $id): ?array
    {
        return $this->byId[$id] ?? null;
    }

    public function label(string $id): string
    {
        $f = $this->byId[$id] ?? [];

        return trim((string) ($f['label'] ?? '')) ?: (string) ($f['code'] ?? $id);
    }

    public function code(string $id): string
    {
        return trim((string) ($this->byId[$id]['code'] ?? '')) ?: $id;
    }

    /** 在哪：'root'、明细编号，或 null（没有这个字段） */
    public function where(string $id): ?string
    {
        foreach ($this->groups() as $g => $fields) {
            if (isset($fields[$id])) {
                return (string) $g;
            }
        }

        return null;
    }

    public function isFormula(string $id): bool
    {
        return isset($this->formulas[$id]);
    }

    public function isNumber(string $id): bool
    {
        return in_array((string) ($this->byId[$id]['type'] ?? ''), RuleSchema::NUMBER_TYPES, true);
    }

    /** 「选择数据」指向哪张表；能选多条的不算（分不清加减谁） @return array{0: int, 1: int}|null */
    public function refOf(string $id): ?array
    {
        $f = $this->byId[$id] ?? [];
        $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
        [$sys, $col] = [(int) ($s['sourceSystemId'] ?? $s['source_system_id'] ?? 0), (int) ($s['sourceColumnId'] ?? $s['source_column_id'] ?? 0)];

        return in_array((string) ($f['type'] ?? ''), ['select_data', 'data_select'], true) && ($s['allowMultiple'] ?? false) !== true && $sys > 0 && $col > 0 ? [$sys, $col] : null;
    }

    /** 小数位：表单上设了就照表单的，没设 2 位，最多 6 位 */
    public function decimals(string $id): int
    {
        $p = $this->byId[$id]['specialSettings']['precision'] ?? null;

        return is_numeric($p) ? min(Dec::SCALE, max(0, (int) $p)) : 2;
    }

    /** 能当条件的字段：文字、数字、日期、选项 @return array<string, mixed>|null */
    public function condition(string $id): ?array
    {
        $f = $this->byId[$id] ?? [];
        $type = (string) ($f['type'] ?? '');
        if (! in_array($type, [...RuleSchema::TEXT_TYPES, ...RuleSchema::NUMBER_TYPES, ...RuleSchema::DATE_TYPES, ...RuleSchema::OPTION_TYPES, 'switch'], true)) {
            return null;
        }
        $options = null;
        foreach ((array) ($f['specialSettings']['options'] ?? []) as $o) {
            $v = is_array($o) ? ($o['value'] ?? $o['label'] ?? null) : $o;
            is_scalar($v) && $options[] = (string) $v;
        }

        return ['id' => $id, 'label' => $this->label($id), 'type' => $type, 'options' => $options];
    }

    /** 一条记录叫什么：第一个有内容的文字类字段 */
    public function title(array $root): string
    {
        foreach ($this->groups()['root'] as $id => $f) {
            $v = $root[$this->code((string) $id)] ?? $root[$id] ?? null;
            if (in_array((string) ($f['type'] ?? ''), ['input_text', 'text', 'input', 'serial_number', 'textarea', 'select', 'radio', 'phone'], true) && is_scalar($v) && trim((string) $v) !== '') {
                return mb_substr(trim((string) $v), 0, 60);
            }
        }

        return '';
    }
}
