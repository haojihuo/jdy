<?php

namespace App\Services\DataFactory;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfDataset;
use App\Models\DfDatasetField;
use App\Models\DfExternalConnection;
use App\Support\CompanyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 创建数据库类型数据集，并同步注册 df_data_sources 供输入节点使用。
 */
final class DatabaseDatasetService
{
    public function __construct(
        private readonly ExternalConnectionService $connections,
        private readonly DatabaseSchemaService $schema,
    ) {}

    /**
     * @param  array{
     *   dataset_name: string,
     *   connection_id: int,
     *   database_name: string,
     *   table_name: string,
     *   sync_mode?: string,
     *   fields: list<array{source_column_name: string, field_name?: string, field_code?: string, field_type?: string}>
     * }  $input
     * @return array<string, mixed>
     */
    public function createDatabaseDataset(int $appId, ?int $companyId, array $input): array
    {
        $datasetName = trim((string) ($input['dataset_name'] ?? ''));
        $connectionId = (int) ($input['connection_id'] ?? 0);
        $databaseName = trim((string) ($input['database_name'] ?? ''));
        $tableName = trim((string) ($input['table_name'] ?? ''));
        $syncMode = trim((string) ($input['sync_mode'] ?? 'full')) ?: 'full';
        $fieldsIn = is_array($input['fields'] ?? null) ? $input['fields'] : [];

        if ($datasetName === '' || $connectionId < 1 || $databaseName === '' || $tableName === '' || $fieldsIn === []) {
            throw new \InvalidArgumentException('请填写数据集名称、连接、库表并至少选择一个字段');
        }

        DynamicMysqlConnection::assertSafeIdentifier($databaseName, '数据库名');
        DynamicMysqlConnection::assertSafeIdentifier($tableName, '表名');

        $conn = $this->connections->findForApp($appId, $connectionId, $companyId);

        $normalizedFields = [];
        foreach ($fieldsIn as $i => $f) {
            if (! is_array($f)) {
                continue;
            }
            $src = trim((string) ($f['source_column_name'] ?? $f['column_name'] ?? ''));
            if ($src === '') {
                continue;
            }
            DynamicMysqlConnection::assertSafeIdentifier($src, '列名');
            $alias = trim((string) ($f['field_name'] ?? $f['alias'] ?? $src));
            $code = trim((string) ($f['field_code'] ?? $src));
            $type = trim((string) ($f['field_type'] ?? 'string'));
            $normalizedFields[] = [
                'source_column_name' => $src,
                'field_name' => $alias !== '' ? $alias : $src,
                'field_code' => $code !== '' ? $code : $src,
                'field_type' => $type !== '' ? $type : 'string',
                'sort_no' => $i,
            ];
        }
        if ($normalizedFields === []) {
            throw new \InvalidArgumentException('请至少选择一个有效字段');
        }

        $datasetCode = $this->uniqueDatasetCode($appId, $datasetName);
        $sourceCode = $this->uniqueSourceCode($appId, $companyId, $datasetCode);

        $sampleRows = $this->fetchSampleRows($conn, $databaseName, $tableName, $normalizedFields);

        return DB::transaction(function () use (
            $appId,
            $companyId,
            $conn,
            $datasetName,
            $datasetCode,
            $sourceCode,
            $databaseName,
            $tableName,
            $syncMode,
            $normalizedFields,
            $sampleRows,
        ) {
            $dataset = DfDataset::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'dataset_code' => $datasetCode,
                'dataset_name' => $datasetName,
                'source_type' => 'database',
                'connection_id' => $conn->id,
                'database_name' => $databaseName,
                'table_name' => $tableName,
                'sync_mode' => $syncMode,
                'status' => 1,
            ]);

            foreach ($normalizedFields as $f) {
                DfDatasetField::query()->create([
                    'dataset_id' => $dataset->id,
                    'field_code' => $f['field_code'],
                    'field_name' => $f['field_name'],
                    'source_column_name' => $f['source_column_name'],
                    'field_type' => $f['field_type'],
                    'sort_no' => $f['sort_no'],
                    'is_selected' => 1,
                ]);
            }

            $dataSource = DfDataSource::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'source_code' => $sourceCode,
                'source_name' => $datasetName,
                'source_type' => 'mysql',
                'source_category' => 'external',
                'connection_type' => 'direct',
                'config_json' => [
                    'dataset_id' => $dataset->id,
                    'external_connection_id' => $conn->id,
                    'database_name' => $databaseName,
                    'table_name' => $tableName,
                    'sync_mode' => $syncMode,
                    'sample_rows_json' => $sampleRows,
                ],
                'status' => 1,
            ]);

            $object = DfDataSourceObject::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'data_source_id' => $dataSource->id,
                'object_code' => 'table_main',
                'object_name' => $tableName,
                'object_type' => 'table',
                'origin_name' => $tableName,
                'schema_name' => $databaseName,
                'status' => 1,
            ]);

            foreach ($normalizedFields as $f) {
                DfDataSourceField::query()->create([
                    'tenant_id' => null,
                    'company_id' => $companyId,
                    'app_id' => $appId,
                    'data_source_id' => $dataSource->id,
                    'object_id' => $object->id,
                    'field_code' => $f['field_code'],
                    'field_name' => $f['field_name'],
                    'field_type' => $f['field_type'],
                    'is_nullable' => 1,
                    'sort_no' => $f['sort_no'],
                    'status' => 1,
                ]);
            }

            $dataset->update(['data_source_id' => $dataSource->id]);

            return [
                'dataset_id' => $dataset->id,
                'dataset_code' => $datasetCode,
                'dataset_name' => $datasetName,
                'source_code' => $sourceCode,
                'data_source_id' => $dataSource->id,
                'connection_id' => $conn->id,
                'database_name' => $databaseName,
                'table_name' => $tableName,
                'field_count' => count($normalizedFields),
            ];
        });
    }

    /**
     * @param  list<array{source_column_name: string, field_name: string, field_code: string}>  $fields
     * @return list<array<string, mixed>>
     */
    private function fetchSampleRows(DfExternalConnection $conn, string $database, string $table, array $fields): array
    {
        $cols = array_map(fn ($f) => $f['source_column_name'], $fields);
        foreach ($cols as $c) {
            DynamicMysqlConnection::assertSafeIdentifier($c, '列名');
        }
        $quoted = array_map(
            static fn (string $c) => DynamicMysqlConnection::quoteIdentifier($c),
            $cols,
        );
        $sql = 'SELECT '.implode(', ', $quoted).' FROM '
            .DynamicMysqlConnection::quoteIdentifier($database).'.'
            .DynamicMysqlConnection::quoteIdentifier($table).' LIMIT 20';

        try {
            $pdo = DynamicMysqlConnection::pdo($conn, $database);
            $stmt = $pdo->query($sql);
            if ($stmt === false) {
                return [];
            }
            $raw = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $out = [];
            foreach ($raw as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $line = [];
                foreach ($fields as $f) {
                    $src = $f['source_column_name'];
                    $key = $f['field_name'];
                    $line[$key] = $row[$src] ?? null;
                }
                $out[] = $line;
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    private function uniqueDatasetCode(int $appId, string $name): string
    {
        $base = Str::slug($name, '_');
        if ($base === '') {
            $base = 'ds';
        }
        $base = Str::limit($base, 48, '');
        $code = $base;
        $n = 0;
        while (DfDataset::query()->where('app_id', $appId)->where('dataset_code', $code)->exists()) {
            $n++;
            $code = $base.'_'.$n;
        }

        return $code;
    }

    private function uniqueSourceCode(int $appId, ?int $companyId, string $seed): string
    {
        $base = 'db_'.Str::limit(Str::slug($seed, '_'), 40, '');
        $code = $base;
        $n = 0;
        while (CompanyScope::findDataSource($appId, $code, $companyId) !== null) {
            $n++;
            $code = $base.'_'.$n;
        }

        return $code;
    }
}
