<?php

namespace App\Services\Flow;

use App\Models\DfResultTable;
use App\Models\DfResultTableField;
use App\Services\Tenant\TenantDataPlane;
use App\Support\CompanyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 将预览形状写入输出物理表（数据面连接）。
 */
final class ResultTableWriter
{
    public function __construct(
        private readonly OutputPhysicalColumnNaming $columnNaming,
        private readonly TenantDataPlane $dataPlane,
        private readonly OutputTableOwnershipGuard $ownershipGuard,
        private readonly CleanTypeCaster $caster = new CleanTypeCaster,
    ) {}

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $extraJson
     * @return array{inserted: int, table: string}
     */
    public function flush(
        string $table,
        int $appId,
        int $flowId,
        array $columns,
        array $rows,
        ?array $extraJson,
        ?int $companyId = null,
    ): array {
        $company = (int) ($companyId ?? 0);
        $this->ownershipGuard->assertReadyForFlush($company, $appId, $flowId, $table);
        $conn = $this->dataPlane->dataConnection($company);
        $db = DB::connection($conn);

        $db->table($table)->delete();

        $now = now()->format('Y-m-d H:i:s');
        $chunkSize = 200;
        $inserted = 0;

        if ($columns === []) {
            if (! Schema::connection($conn)->hasColumn($table, 'df_row')) {
                return ['inserted' => 0, 'table' => $table];
            }
            $batch = [];
            foreach ($rows as $r) {
                $json = json_encode(is_array($r) ? $r : [], JSON_UNESCAPED_UNICODE);
                if ($json === false) {
                    $json = '{}';
                }
                $batch[] = [
                    'df_row' => $json,
                    'df_created_at' => $now,
                ];
                if (count($batch) >= $chunkSize) {
                    $db->table($table)->insert($batch);
                    $inserted += count($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $db->table($table)->insert($batch);
                $inserted += count($batch);
            }

            return ['inserted' => $inserted, 'table' => $table];
        }

        $preferred = $this->parsePreferredMap($extraJson);
        $registry = $this->loadRegistryColumns($appId, $flowId, $table, $companyId);
        $registryMap = $registry['label_to_physical'];
        $typeByPhys = $registry['type_by_physical'];
        $map = $this->buildEffectiveLabelToPhysical($columns, $preferred, $registryMap);
        $physCols = array_values(array_unique(array_values($map)));
        $hasDualJson = Schema::connection($conn)->hasColumn($table, 'df_row');

        $batch = [];
        foreach ($rows as $r) {
            $rowArr = PreviewRowNormalizer::toAssociativeArray($r);
            $line = ['df_created_at' => $now];
            foreach ($physCols as $phys) {
                $line[$phys] = null;
            }
            foreach ($map as $label => $phys) {
                $ft = $typeByPhys[$phys] ?? FieldTypeToMysql::TYPE_STRING;
                $line[$phys] = $this->convertCell(
                    $this->pickRowValue($rowArr, (string) $label),
                    $ft,
                    $table,
                    (string) $phys,
                );
            }
            if ($hasDualJson) {
                $payload = [];
                foreach ($columns as $c) {
                    $payload[$c] = $this->pickRowValue($rowArr, (string) $c);
                }
                $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
                $line['df_row'] = $json === false ? '{}' : $json;
            }
            $batch[] = $line;
            if (count($batch) >= $chunkSize) {
                $db->table($table)->insert($batch);
                $inserted += count($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $db->table($table)->insert($batch);
            $inserted += count($batch);
        }

        return ['inserted' => $inserted, 'table' => $table];
    }

    /**
     * @param  array<string, mixed>|null  $extraJson
     * @return array<string, string>|null
     */
    private function parsePreferredMap(?array $extraJson): ?array
    {
        if ($extraJson === null || $extraJson === []) {
            return null;
        }
        $raw = $extraJson['column_label_to_physical'] ?? $extraJson['columnLabelToPhysical'] ?? null;
        if (! is_array($raw) || $raw === []) {
            return null;
        }
        $out = [];
        foreach ($raw as $k => $v) {
            $label = trim((string) $k);
            $phys = trim((string) $v);
            if ($label === '' || $phys === '') {
                continue;
            }
            $out[$label] = $phys;
        }

        return $out === [] ? null : $out;
    }

    /**
     * @return array{label_to_physical: array<string, string>|null, type_by_physical: array<string, string>}
     */
    private function loadRegistryColumns(int $appId, int $flowId, string $table, ?int $companyId): array
    {
        $q = DfResultTable::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->where('table_name', $table);
        CompanyScope::applyCompany($q, $companyId);
        $rt = $q->first();
        if (! $rt) {
            return ['label_to_physical' => null, 'type_by_physical' => []];
        }
        $fields = DfResultTableField::query()
            ->where('result_table_id', (int) $rt->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get(['field_code', 'field_name', 'field_type']);
        if ($fields->isEmpty()) {
            return ['label_to_physical' => null, 'type_by_physical' => []];
        }
        $out = [];
        $types = [];
        foreach ($fields as $f) {
            $code = trim((string) $f->field_code);
            $name = trim((string) $f->field_name);
            if ($code === '' || $code === 'df_row') {
                continue;
            }
            $types[$code] = FieldTypeToMysql::normalize((string) ($f->field_type ?? 'string'));
            if ($name !== '') {
                $out[$name] = $code;
            }
        }

        return [
            'label_to_physical' => $out === [] ? null : $out,
            'type_by_physical' => $types,
        ];
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, string>|null  $preferred
     * @param  array<string, string>|null  $registry
     * @return array<string, string>
     */
    private function buildEffectiveLabelToPhysical(array $columns, ?array $preferred, ?array $registry): array
    {
        $computed = $this->columnNaming->labelToPhysicalMap($columns);
        $out = [];
        foreach ($columns as $raw) {
            $label = trim((string) $raw);
            if ($label === '') {
                continue;
            }
            if ($preferred !== null && isset($preferred[$label])) {
                $out[$label] = $preferred[$label];

                continue;
            }
            if ($registry !== null && isset($registry[$label])) {
                $out[$label] = $registry[$label];

                continue;
            }
            $out[$label] = $computed[$label] ?? ($this->columnNaming->labelToPhysicalMap([$label])[$label] ?? '');
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function pickRowValue(array $row, string $label): mixed
    {
        if (array_key_exists($label, $row)) {
            return $row[$label];
        }
        $t = trim($label);
        if ($t !== $label && array_key_exists($t, $row)) {
            return $row[$t];
        }
        foreach ($row as $k => $v) {
            if (is_string($k) && trim($k) === $t) {
                return $v;
            }
        }

        return null;
    }

    private function convertCell(mixed $v, string $fieldType, string $table, string $phys): mixed
    {
        if ($v === null) {
            return null;
        }
        if (is_string($v) && trim($v) === '') {
            return null;
        }
        $casted = $this->caster->castForMysql($v, $fieldType);
        if ($casted === null) {
            Log::warning('datafactory.result_cell_cast_failed', [
                'table' => $table,
                'column' => $phys,
                'field_type' => $fieldType,
            ]);

            return null;
        }
        $norm = FieldTypeToMysql::normalize($fieldType);
        if ($norm === FieldTypeToMysql::TYPE_STRING && is_string($casted)) {
            return Str::limit($casted, 255, '');
        }
        if ($norm === FieldTypeToMysql::TYPE_TEXT && is_string($casted)) {
            return Str::limit($casted, 65000, '');
        }

        return $casted;
    }
}
