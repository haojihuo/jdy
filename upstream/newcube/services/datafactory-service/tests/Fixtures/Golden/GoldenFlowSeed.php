<?php

namespace Tests\Fixtures\Golden;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Models\DfFlowNode;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\OutputColumnTypeResolver;
use App\Services\Flow\OutputPreviewShapeBuilder;

/**
 * Golden Flow 种子：RefreshDatabase 测库内写 df_*，不碰生产。
 */
final class GoldenFlowSeed
{
    /**
     * @return array<string, mixed>
     */
    public static function load(string $id): array
    {
        $path = __DIR__.DIRECTORY_SEPARATOR.'golden-'.$id.'.php';

        return require $path;
    }

    /**
     * @param  list<array<string, mixed>>  $sources
     */
    public static function seedSources(array $sources): void
    {
        foreach ($sources as $src) {
            self::seedOne($src);
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{fixture: array<string, mixed>, flow_id: int, shape: array{columns: list<string>, rows: list<array<string, mixed>>}, types: list<array<string, mixed>>}
     */
    public static function saveAndShape(array $fixture): array
    {
        self::seedSources($fixture['sources'] ?? []);
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => (string) ($fixture['flow_name'] ?? 'golden'),
            'canvas_json' => null,
            'nodes' => $fixture['nodes'] ?? [],
            'edges' => $fixture['edges'] ?? [],
        ]);
        $outId = (int) DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'output')
            ->value('id');
        $shape = app(OutputPreviewShapeBuilder::class)->buildForOutputNode(
            1,
            (int) $saved['flow_id'],
            $outId,
            null,
        );
        $types = app(OutputColumnTypeResolver::class)->resolveForOutputNode(
            1,
            (int) $saved['flow_id'],
            $outId,
            null,
        );

        return [
            'fixture' => $fixture,
            'flow_id' => (int) $saved['flow_id'],
            'shape' => $shape,
            'types' => $types,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function indexBy(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $out[(string) ($row[$key] ?? '')] = $row;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $src
     */
    private static function seedOne(array $src): void
    {
        $code = (string) $src['source_code'];
        $type = (string) ($src['source_type'] ?? 'file');
        $fields = $src['fields'] ?? [];
        $rows = $src['rows'] ?? [];
        $objectType = $type === 'mysql' ? 'mysql_table' : 'file_sheet';

        $config = [];
        if ($type === 'mysql') {
            $config['sample_rows_json'] = $rows;
        }

        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => $code,
            'source_name' => (string) ($src['source_name'] ?? $code),
            'source_type' => $type,
            'source_category' => $type === 'mysql' ? 'database' : 'import',
            'connection_type' => $type === 'mysql' ? 'pull' : 'push',
            'config_json' => $config,
            'status' => 1,
        ]);
        $obj = DfDataSourceObject::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_code' => 'sheet1',
            'object_name' => 'Sheet1',
            'object_type' => $objectType,
            'origin_name' => 's1',
            'schema_name' => null,
            'primary_key_json' => null,
            'extra_json' => null,
            'status' => 1,
        ]);
        foreach ($fields as $i => $f) {
            DfDataSourceField::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'object_id' => $obj->id,
                'field_code' => (string) $f['field_code'],
                'field_name' => (string) $f['field_name'],
                'field_type' => (string) $f['field_type'],
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'is_partition_key' => 0,
                'sort_no' => $i,
                'status' => 1,
            ]);
        }
        if ($type !== 'mysql') {
            $job = DfFileImportJob::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'job_no' => 'job_'.$code.'_'.bin2hex(random_bytes(4)),
                'import_type' => 'csv',
                'file_name' => 't.csv',
                'file_ext' => 'csv',
                'mime_type' => 'text/csv',
                'file_size' => 1,
                'storage_disk' => 'local',
                'storage_path' => '/dev/null',
                'parse_status' => 'success',
                'parsed_rows' => count($rows),
                'sample_rows_json' => $rows,
                'parsed_at' => now(),
            ]);
            $ds->config_json = ['active_import_job_id' => (int) $job->id];
            $ds->save();
        }
    }
}
