<?php

namespace App\Services\Flow;

use App\Models\DfNodeOutputConfig;
use App\Models\DfResultTable;
use App\Models\DfResultTableField;
use App\Services\Tenant\ResultStorageResolver;
use App\Services\Tenant\TenantDataPlane;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Output result table DDL: typed CREATE / ADD missing columns. Never MODIFY existing types on save.
 * Materialize may DROP + CREATE via rebuild=true.
 */
class OutputResultTableProvisioner
{
    /** MySQL table name max length */
    private const MAX_TABLE_NAME_LEN = 64;

    public function __construct(
        private readonly OutputPhysicalColumnNaming $columnNaming,
        private readonly TenantDataPlane $dataPlane,
        private readonly ResultStorageResolver $storageResolver,
        private readonly OutputColumnTypeResolver $typeResolver,
        private readonly OutputTableOwnershipGuard $ownershipGuard,
    ) {}

    /**
     * @param  list<string>  $visibleColumnCodes  preview labels (output_visible_fields)
     */
    public function ensureForOutputNode(
        int $appId,
        int $flowId,
        string $flowCode,
        int $nodeId,
        string $datasetName,
        string $targetTableName,
        array $visibleColumnCodes,
        ?int $companyId = null,
        bool $rebuild = false,
    ): void {
        $physicalTable = Str::limit(trim($targetTableName), self::MAX_TABLE_NAME_LEN, '');
        $this->assertSafeMysqlIdentifier($physicalTable);
        $company = (int) ($companyId ?? 0);
        $this->ownershipGuard->assertReadyForMutation($company, $appId, $flowId, $nodeId, $physicalTable);
        $conn = $this->dataPlane->dataConnection($company);

        $specs = $this->uniquifySpecPhysicalColumns(
            $this->resolveSpecs($appId, $flowId, $nodeId, $visibleColumnCodes),
        );
        $this->syncOutputColumnMap($nodeId, $specs);

        $tableExisted = Schema::connection($conn)->hasTable($physicalTable);
        if ($rebuild && $tableExisted) {
            try {
                Schema::connection($conn)->dropIfExists($physicalTable);
            } catch (Throwable $e) {
                Log::error('datafactory.drop_result_table_failed', [
                    'table' => $physicalTable,
                    'flow_id' => $flowId,
                    'company_id' => $companyId,
                    'error' => $e->getMessage(),
                ]);
                throw ValidationException::withMessages([
                    'nodes' => 'rebuild output table failed: '.$physicalTable.' ('.$e->getMessage().')',
                ]);
            }
            $tableExisted = false;
        }

        if (! $tableExisted) {
            if (! $rebuild) {
                throw new OutputTableOwnershipException(
                    OutputTableOwnershipGuard::REASON_PHYSICAL_MISSING,
                    $company,
                    $flowId,
                    $physicalTable,
                );
            }
            try {
                $this->createPhysicalTable($conn, $physicalTable, $specs);
            } catch (Throwable $e) {
                Log::error('datafactory.create_result_table_failed', [
                    'table' => $physicalTable,
                    'flow_id' => $flowId,
                    'company_id' => $companyId,
                    'connection' => $conn,
                    'error' => $e->getMessage(),
                ]);
                throw ValidationException::withMessages([
                    'nodes' => 'create output table failed: '.$physicalTable.' ('.$e->getMessage().')',
                ]);
            }
        } else {
            Log::info('datafactory.result_table_skip_create_exists', [
                'table' => $physicalTable,
                'flow_id' => $flowId,
                'connection' => $conn,
            ]);
            $this->addMissingPhysicalColumns($physicalTable, $specs, $flowId, $conn);
        }

        $resultTable = $this->upsertResultTableRegistry(
            $appId,
            $flowId,
            $flowCode,
            $datasetName,
            $physicalTable,
            $companyId,
        );

        $this->replaceResultFieldRows($resultTable->id, $appId, $specs, $companyId);
    }

    /**
     * Control-plane insert only. Does not create or drop a physical table.
     *
     * @return array{id: int, table: string}
     */
    public function insertCreatingRegistry(
        int $appId,
        int $flowId,
        string $flowCode,
        string $datasetName,
        int $companyId,
    ): array {
        if ($companyId < 1) {
            throw new OutputTableOwnershipException(OutputTableOwnershipGuard::REASON_COMPANY, $companyId, $flowId, '');
        }

        return OutputTableOwnershipGuard::reserveUniqueName(
            $companyId,
            $appId,
            $flowId,
            function (string $name) use ($appId, $flowId, $flowCode, $datasetName, $companyId): int {
                $row = new DfResultTable;
                $row->tenant_id = null;
                $row->company_id = $companyId;
                $row->app_id = $appId;
                $row->flow_id = $flowId;
                $row->dataset_name = Str::limit($datasetName, 128, '');
                $row->dataset_code = Str::limit('ds_'.$appId.'_f'.$flowId, 64, '');
                $row->table_name = $name;
                $row->table_comment = Str::limit('flow output flow='.($flowCode !== '' ? $flowCode : (string) $flowId), 500, '');
                $row->storage_type = $this->storageResolver->storageTypeForRegistry($companyId);
                $row->storage_database = $this->storageResolver->storageDatabaseName($companyId);
                $row->status = 0;
                $row->save();

                return (int) $row->id;
            },
        );
    }

    /**
     * CREATE TABLE for a status=0 registry row. Never calls dropIfExists.
     *
     * @param  list<string>  $visibleColumnCodes
     */
    public function createNewRegisteredTable(
        int $registryId,
        int $appId,
        int $flowId,
        string $flowCode,
        int $nodeId,
        string $datasetName,
        string $targetTableName,
        array $visibleColumnCodes,
        int $companyId,
    ): void {
        unset($flowCode);
        $physicalTable = Str::limit(trim($targetTableName), self::MAX_TABLE_NAME_LEN, '');
        $this->assertSafeMysqlIdentifier($physicalTable);
        $this->ownershipGuard->assertReadyForCreate($companyId, $appId, $flowId, $nodeId, $physicalTable, $registryId);
        $conn = $this->dataPlane->dataConnection($companyId);
        if (Schema::connection($conn)->hasTable($physicalTable)) {
            throw new OutputTableOwnershipException(
                OutputTableOwnershipGuard::REASON_PHYSICAL_EXISTS,
                $companyId,
                $flowId,
                $physicalTable,
            );
        }

        $specs = $this->uniquifySpecPhysicalColumns(
            $this->resolveSpecs($appId, $flowId, $nodeId, $visibleColumnCodes),
        );
        $this->syncOutputColumnMap($nodeId, $specs);
        try {
            $this->createPhysicalTable($conn, $physicalTable, $specs);
        } catch (Throwable $e) {
            Log::error('datafactory.create_result_table_failed', [
                'table' => $physicalTable,
                'flow_id' => $flowId,
                'company_id' => $companyId,
                'connection' => $conn,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $updated = DfResultTable::query()
            ->where('id', $registryId)
            ->where('company_id', $companyId)
            ->where('flow_id', $flowId)
            ->where('table_name', $physicalTable)
            ->where('status', 0)
            ->update([
                'status' => 1,
                'dataset_name' => Str::limit($datasetName, 128, ''),
                'updated_at' => now(),
            ]);
        if ($updated !== 1) {
            throw new OutputTableOwnershipException(
                OutputTableOwnershipGuard::REASON_CREATING,
                $companyId,
                $flowId,
                $physicalTable,
            );
        }
    }

    /**
     * @param  list<string>  $visibleColumnCodes
     * @return list<array{
     *   field: string,
     *   label: string,
     *   origin_field: string|null,
     *   field_type: string,
     *   mysql_type: string,
     *   sort: int,
     *   checked: bool,
     *   physical_column: string
     * }>
     */
    private function resolveSpecs(int $appId, int $flowId, int $nodeId, array $visibleColumnCodes): array
    {
        $visible = [];
        foreach ($visibleColumnCodes as $raw) {
            $s = trim((string) $raw);
            if ($s !== '') {
                $visible[] = $s;
            }
        }
        $specs = $this->typeResolver->resolveForOutputNode(
            $appId,
            $flowId,
            $nodeId,
            $visible === [] ? null : $visible,
        );
        if ($specs !== []) {
            return $specs;
        }
        if ($visible === []) {
            return [];
        }

        $phys = $this->columnNaming->uniquePhysicalNames($visible);
        $out = [];
        foreach ($phys as $i => $col) {
            $label = trim((string) ($visible[$i] ?? $col));
            if ($label === '') {
                $label = $col;
            }
            $type = FieldTypeToMysql::applyCodeLikeOverride(FieldTypeToMysql::TYPE_STRING, $label, $label);
            $out[] = [
                'field' => $label,
                'label' => $label,
                'origin_field' => null,
                'field_type' => $type,
                'mysql_type' => FieldTypeToMysql::mysqlType($type),
                'sort' => $i,
                'checked' => true,
                'physical_column' => $col,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{physical_column: string, field_type: string, label: string}>  $specs
     * @return list<array{physical_column: string, field_type: string, label: string}>
     */
    private function uniquifySpecPhysicalColumns(array $specs): array
    {
        $used = [];
        $autoIdx = 0;
        foreach ($specs as $i => $spec) {
            $col = trim((string) ($spec['physical_column'] ?? ''));
            if ($col === '' || isset($used[$col])) {
                $seed = trim((string) ($spec['field'] ?? $spec['label'] ?? 'col'));
                $col = $this->columnNaming->allocatePhysicalName(
                    $seed !== '' ? $seed : 'col',
                    $used,
                    $autoIdx,
                );
            }
            $used[$col] = true;
            $specs[$i]['physical_column'] = $col;
        }

        return $specs;
    }

    /**
     * @param  list<array{physical_column?: string, field?: string, label?: string, origin_field?: string|null}>  $specs
     */
    private function syncOutputColumnMap(int $nodeId, array $specs): void
    {
        $cfg = DfNodeOutputConfig::query()->where('node_id', $nodeId)->first();
        if (! $cfg) {
            return;
        }
        $map = [];
        foreach ($specs as $s) {
            $phys = trim((string) ($s['physical_column'] ?? ''));
            if ($phys === '') {
                continue;
            }
            foreach ([(string) ($s['field'] ?? ''), (string) ($s['origin_field'] ?? ''), (string) ($s['label'] ?? '')] as $k) {
                $k = trim($k);
                if ($k === '' || isset($map[$k])) {
                    continue;
                }
                $map[$k] = $phys;
            }
        }
        $extra = is_array($cfg->extra_json) ? $cfg->extra_json : [];
        if ($map !== []) {
            $extra['column_label_to_physical'] = $map;
            $cfg->extra_json = $extra;
            $cfg->save();
        }
    }

    /**
     * @param  list<array{physical_column: string, field_type: string, label: string}>  $specs
     */
    private function createPhysicalTable(string $conn, string $physicalTable, array $specs): void
    {
        Schema::connection($conn)->create($physicalTable, function (Blueprint $table) use ($specs): void {
            $table->bigIncrements('id')->comment('pk');
            if ($specs === []) {
                $table->json('df_row')->nullable()->comment('row json placeholder');
            } else {
                $used = [];
                foreach ($specs as $spec) {
                    $col = (string) $spec['physical_column'];
                    if ($col === '' || isset($used[$col])) {
                        continue;
                    }
                    $used[$col] = true;
                    $this->assertSafeMysqlIdentifier($col);
                    FieldTypeToMysql::addColumn(
                        $table,
                        $col,
                        (string) $spec['field_type'],
                        (string) $spec['label'],
                    );
                }
                $table->json('df_row')->nullable()->comment('row json');
            }
            $table->timestamp('df_created_at')->useCurrent()->comment('row created at');
        });
    }

    private function assertSafeMysqlIdentifier(string $name): void
    {
        if ($name === '' || strlen($name) > self::MAX_TABLE_NAME_LEN) {
            throw ValidationException::withMessages(['nodes' => 'invalid mysql identifier']);
        }
        if (! preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw ValidationException::withMessages(['nodes' => 'mysql identifier must be [A-Za-z0-9_]: '.$name]);
        }
    }

    /**
     * @param  list<array{physical_column: string, field_type: string, label: string}>  $specs
     */
    private function addMissingPhysicalColumns(string $physicalTable, array $specs, int $flowId, string $conn): void
    {
        foreach ($specs as $spec) {
            $c = (string) $spec['physical_column'];
            if ($c === '' || strlen($c) > 63) {
                continue;
            }
            if (! preg_match('/^[a-zA-Z0-9_]+$/', $c)) {
                continue;
            }
            if (Schema::connection($conn)->hasColumn($physicalTable, $c)) {
                continue;
            }
            try {
                Schema::connection($conn)->table($physicalTable, function (Blueprint $table) use ($spec, $c): void {
                    FieldTypeToMysql::addColumn(
                        $table,
                        $c,
                        (string) $spec['field_type'],
                        (string) $spec['label'],
                    );
                });
            } catch (Throwable $e) {
                Log::error('datafactory.add_result_table_column_failed', [
                    'table' => $physicalTable,
                    'column' => $c,
                    'flow_id' => $flowId,
                    'error' => $e->getMessage(),
                ]);
                throw ValidationException::withMessages([
                    'nodes' => 'add output column failed: '.$physicalTable.'.'.$c.' ('.$e->getMessage().')',
                ]);
            }
        }
    }

    private function upsertResultTableRegistry(
        int $appId,
        int $flowId,
        string $flowCode,
        string $datasetName,
        string $physicalTable,
        ?int $companyId,
    ): DfResultTable {
        $datasetCode = Str::limit('ds_'.$appId.'_f'.$flowId, 64, '');

        $keys = ['app_id' => $appId, 'dataset_code' => $datasetCode];
        if ($companyId !== null && $companyId > 0) {
            $keys['company_id'] = $companyId;
        }

        /** @var DfResultTable $row */
        $row = DfResultTable::query()->updateOrCreate(
            $keys,
            [
                'tenant_id' => null,
                'company_id' => $companyId,
                'flow_id' => $flowId,
                'dataset_name' => Str::limit($datasetName, 128, ''),
                'table_name' => $physicalTable,
                'table_comment' => Str::limit('flow output flow='.($flowCode !== '' ? $flowCode : (string) $flowId), 500, ''),
                'storage_type' => $this->storageResolver->storageTypeForRegistry($companyId),
                'storage_database' => $this->storageResolver->storageDatabaseName($companyId),
                'last_update_time' => now(),
                'status' => 1,
            ],
        );

        return $row;
    }

    /**
     * @param  list<array{
     *   physical_column: string,
     *   label: string,
     *   field_type: string,
     *   mysql_type: string,
     *   origin_field: string|null
     * }>  $specs
     */
    private function replaceResultFieldRows(
        int $resultTableId,
        int $appId,
        array $specs,
        ?int $companyId = null,
    ): void {
        DfResultTableField::query()->where('result_table_id', $resultTableId)->delete();

        $sort = 0;
        if ($specs === []) {
            DfResultTableField::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'result_table_id' => $resultTableId,
                'field_code' => 'df_row',
                'field_name' => "\u{6574}\u{884c}JSON",
                'field_type' => 'json',
                'mysql_type' => 'json',
                'field_length' => null,
                'field_scale' => null,
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'source_expr' => null,
                'sort_no' => $sort++,
                'status' => 1,
            ]);

            return;
        }

        foreach ($specs as $spec) {
            $col = (string) $spec['physical_column'];
            $display = (string) ($spec['label'] ?? $col);
            $display = FieldTypeToMysql::comment($display);
            $display = Str::limit($display, 128, '');
            $ft = (string) $spec['field_type'];
            DfResultTableField::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'result_table_id' => $resultTableId,
                'field_code' => $col,
                'field_name' => $display !== '' ? $display : $col,
                'field_type' => $ft,
                'mysql_type' => (string) ($spec['mysql_type'] ?? FieldTypeToMysql::mysqlType($ft)),
                'field_length' => FieldTypeToMysql::fieldLength($ft),
                'field_scale' => FieldTypeToMysql::fieldScale($ft),
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'source_expr' => isset($spec['origin_field']) && is_string($spec['origin_field']) && $spec['origin_field'] !== ''
                    ? Str::limit($spec['origin_field'], 500, '')
                    : null,
                'sort_no' => $sort++,
                'status' => 1,
            ]);
        }
    }
}
