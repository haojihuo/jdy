<?php

namespace App\Services\Flow;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Services\Cache\DataFactoryCacheService;
use App\Services\DataFactory\Cube\CubeCatalogFieldSync;
use App\Services\DataFactory\Cube\CubeDataSourceAdapter;
use App\Services\DataFactory\Cube\CubeRegisteredFieldLabelSync;
use App\Support\CompanyScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 读取数据源样例行并规范列键：CUBE 用 field_code（表头见 preview_layout），文件/库仍用 field_name。
 */
class DataSourcePreviewReader
{
    public function __construct(
        private readonly DataFactoryCacheService $cache,
        private readonly CubeDataSourceAdapter $cubeAdapter,
        private readonly CubeRegisteredFieldLabelSync $cubeLabelSync,
        private readonly CubeCatalogFieldSync $catalogSync,
    ) {}
    /**
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, preview_layout?: array|null}
     */
    public function preview(int $appId, string $sourceCode, ?int $companyId = null, bool $full = false): array
    {
        $source = CompanyScope::findDataSource($appId, $sourceCode, $companyId);
        if (! $source) {
            throw (new ModelNotFoundException)->setModel(DfDataSource::class, [$sourceCode]);
        }
        if ((string) $source->source_type === 'cube_menu') {
            return $this->previewFromCube($source, $companyId, $full);
        }

        return $this->cache->rememberSourcePreview($appId, $sourceCode, $companyId, function () use ($appId, $sourceCode, $companyId) {
            return $this->previewFromDb($appId, $sourceCode, $companyId);
        });
    }

    /**
     * Live-read CUBE instances. Preview caps at cube_preview_limit; $full paginates for materialize.
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, preview_layout?: array|null}
     */
    private function previewFromCube(DfDataSource $source, ?int $companyId, bool $full): array
    {
        $cid = $companyId ?? (int) ($source->company_id ?? 0);
        $liveFields = $this->catalogSync->syncCatalog($source, $cid);
        $config = (array) ($source->config_json ?? []);
        $systemId = (int) ($config['system_id'] ?? 0);
        $columnId = (int) ($config['column_id'] ?? 0);

        $object = DfDataSourceObject::query()
            ->where('data_source_id', $source->id)
            ->orderBy('id')
            ->first();

        $columns = [];
        /** @var list<array{field_code: string, field_name: string}> $fieldPairs */
        $fieldPairs = [];
        $fieldCodes = [];
        if ($object) {
            $fields = DfDataSourceField::query()
                ->where('data_source_id', $source->id)
                ->where('object_id', $object->id)
                ->where('status', 1)
                ->orderBy('sort_no')
                ->orderBy('id')
                ->get(['field_code', 'field_name']);
            foreach ($fields as $f) {
                $fieldPairs[] = [
                    'field_code' => (string) $f->field_code,
                    'field_name' => (string) $f->field_name,
                ];
            }
        }
        $fieldPairs = $this->cubeLabelSync->overlay($source, $cid, $fieldPairs, $liveFields);
        foreach ($fieldPairs as $pair) {
            $code = (string) $pair['field_code'];
            $fieldCodes[] = $code;
            $columns[] = $code;
        }

        $fromConfig = is_array($config['preview_layout'] ?? null) ? $config['preview_layout'] : null;

        $raw = $full
            ? $this->cubeAdapter->query($cid, [
                'system_id' => $systemId,
                'column_id' => $columnId,
                'field_codes' => $fieldCodes,
            ])
            : $this->cubeAdapter->preview($cid, $systemId, $columnId, $fieldCodes);

        $rows = $this->normalizeRows($raw['rows'] ?? [], $columns, $fieldPairs);
        $previewLayout = $this->cubePreviewLayout($fromConfig, $columns, $fieldPairs)
            ?? $this->synthesizeCubeLayoutFromPairs($columns, $fieldPairs)
            ?? $this->synthesizeFlatPreviewLayout($columns, $rows, true);

        return ['columns' => $columns, 'rows' => $rows, 'preview_layout' => $previewLayout];
    }

    private function previewFromDb(int $appId, string $sourceCode, ?int $companyId = null): array
    {
        $source = CompanyScope::findDataSource($appId, $sourceCode, $companyId);
        if (! $source) {
            throw (new ModelNotFoundException)->setModel(DfDataSource::class, [$sourceCode]);
        }

        $config = (array) ($source->config_json ?? []);
        $jobId = isset($config['active_import_job_id']) ? (int) $config['active_import_job_id'] : 0;

        $rawRows = [];
        if ($source->source_type === 'mysql' && isset($config['sample_rows_json']) && is_array($config['sample_rows_json'])) {
            $rawRows = $config['sample_rows_json'];
        } elseif ($jobId > 0) {
            $job = DfFileImportJob::query()
                ->where('id', $jobId)
                ->where('data_source_id', $source->id)
                ->first();
            if ($job) {
                $rawRows = is_array($job->sample_rows_json) ? $job->sample_rows_json : [];
            }
        }

        $object = DfDataSourceObject::query()
            ->where('data_source_id', $source->id)
            ->orderBy('id')
            ->first();

        $columns = [];
        /** @var list<array{field_code: string, field_name: string}> $fieldPairs */
        $fieldPairs = [];
        if ($object) {
            $fields = DfDataSourceField::query()
                ->where('data_source_id', $source->id)
                ->where('object_id', $object->id)
                ->where('status', 1)
                ->orderBy('sort_no')
                ->orderBy('id')
                ->get(['field_code', 'field_name']);
            foreach ($fields as $f) {
                $fieldPairs[] = [
                    'field_code' => (string) $f->field_code,
                    'field_name' => (string) $f->field_name,
                ];
                $columns[] = (string) $f->field_name;
            }
        }

        $rows = $this->normalizeRows($rawRows, $columns, $fieldPairs);

        $previewLayout = $this->resolvePreviewLayout($source, $jobId, $columns, $rows);

        // 主表 fill-down / 子表展开由前端按「是否勾选子表字段」决定，此处返回原始样例

        return ['columns' => $columns, 'rows' => $rows, 'preview_layout' => $previewLayout];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function resolvePreviewLayout(DfDataSource $source, int $jobId, array $columns, array $rows): ?array
    {
        $config = (array) ($source->config_json ?? []);
        $fromConfig = $config['preview_layout'] ?? null;
        if (is_array($fromConfig) && $fromConfig !== []) {
            return $fromConfig;
        }
        if ($jobId > 0) {
            $job = DfFileImportJob::query()
                ->where('id', $jobId)
                ->where('data_source_id', $source->id)
                ->first();
            $fromJob = $job?->preview_layout_json;
            if (is_array($fromJob) && $fromJob !== []) {
                return $fromJob;
            }
        }

        $trustFieldMetadata = in_array((string) $source->source_type, ['mysql', 'cube_menu'], true);

        return $this->synthesizeFlatPreviewLayout($columns, $rows, $trustFieldMetadata);
    }

    /**
     * @param  array<string, mixed>|null  $fromConfig
     * @param  list<string>  $columns
     * @param  list<array{field_code: string, field_name: string}>  $fieldPairs
     * @return array<string, mixed>|null
     */
    private function cubePreviewLayout(?array $fromConfig, array $columns, array $fieldPairs): ?array
    {
        if ($fromConfig === null || $fromConfig === [] || $columns === []) {
            return null;
        }
        $sub = is_array($fromConfig['sub_fields'] ?? null) ? $fromConfig['sub_fields'] : [];
        $main = is_array($fromConfig['main_fields'] ?? null) ? $fromConfig['main_fields'] : [];
        if ($sub === [] && $main === []) {
            return null;
        }

        $display = [];
        foreach ($fieldPairs as $pair) {
            $display[$pair['field_code']] = $pair['field_name'];
            $display[$pair['field_name']] = $pair['field_name'];
        }
        $labels = [];
        foreach ($columns as $col) {
            $labels[] = (string) ($display[$col] ?? $col);
        }
        $hasSub = $sub !== [];

        return [
            'header_rows' => [$labels],
            'header_merges' => [],
            'rowspan_columns' => $hasSub
                ? array_values(array_filter($main, static fn ($c) => in_array($c, $columns, true)))
                : [],
            'column_keys' => array_values($columns),
            'column_display_names' => array_combine($columns, $labels) ?: [],
            'main_fields' => array_values(array_filter($main, static fn ($c) => in_array($c, $columns, true))),
            'sub_fields' => array_values(array_filter($sub, static fn ($c) => in_array($c, $columns, true))),
            'expanded' => $sub !== [],
            'table_types' => is_array($fromConfig['table_types'] ?? null) ? $fromConfig['table_types'] : [],
        ];
    }

    /**
     * Main-only CUBE: no sub_fields in config still needs code → live label.
     *
     * @param  list<string>  $columns
     * @param  list<array{field_code: string, field_name: string}>  $fieldPairs
     * @return array<string, mixed>|null
     */
    private function synthesizeCubeLayoutFromPairs(array $columns, array $fieldPairs): ?array
    {
        if ($columns === [] || $fieldPairs === []) {
            return null;
        }
        $display = [];
        foreach ($fieldPairs as $pair) {
            $display[$pair['field_code']] = $pair['field_name'];
            $display[$pair['field_name']] = $pair['field_name'];
        }
        $labels = [];
        $names = [];
        foreach ($columns as $col) {
            $label = (string) ($display[$col] ?? $col);
            $labels[] = $label;
            $names[$col] = $label;
        }

        return [
            'header_rows' => [$labels],
            'header_merges' => [],
            'rowspan_columns' => [],
            'column_keys' => array_values($columns),
            'column_display_names' => $names,
        ];
    }

    /**
     * 普通表无持久化 layout 时：用列元数据或样例表头行合成单层 header_rows（仅展示）。
     *
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function synthesizeFlatPreviewLayout(array $columns, array $rows, bool $trustFieldMetadata = false): ?array
    {
        if ($columns === []) {
            return null;
        }

        $labels = $columns;
        if (! $trustFieldMetadata) {
            $first = $rows[0] ?? null;
            if (is_array($first) && $this->columnsMetadataLooksLikeRowData($columns, $first)) {
                $inferred = $this->inferHeaderLabelsWithoutLayout($columns, $rows);
                if ($inferred !== null) {
                    $labels = $inferred;
                }
            }
        }

        $columnDisplayNames = [];
        foreach ($columns as $i => $key) {
            $label = (string) ($labels[$i] ?? $key);
            if ($label !== '' && $label !== $key) {
                $columnDisplayNames[$key] = $label;
            } elseif ($label !== '') {
                $columnDisplayNames[$key] = $label;
            }
        }

        return [
            'header_rows' => [array_values($labels)],
            'header_merges' => [],
            'rowspan_columns' => [],
            'column_keys' => array_values($columns),
            'column_display_names' => $columnDisplayNames !== [] ? $columnDisplayNames : null,
        ];
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $firstRow
     */
    private function columnsMetadataLooksLikeRowData(array $columns, array $firstRow): bool
    {
        if (count($columns) < 2) {
            return false;
        }

        $same = 0;
        $nonEmpty = 0;
        foreach ($columns as $col) {
            $key = trim((string) $col);
            if ($key === '') {
                continue;
            }
            $cell = trim((string) ($firstRow[$key] ?? ''));
            if ($cell === '') {
                continue;
            }
            $nonEmpty++;
            if ($cell === $key) {
                $same++;
            }
        }
        if ($nonEmpty >= 2 && $same >= max(2, (int) ceil($nonEmpty * 0.6))) {
            return true;
        }

        $dataLikeHeaders = 0;
        foreach ($columns as $col) {
            $c = trim((string) $col);
            if ($c === '') {
                continue;
            }
            if (preg_match('/^[0-9a-f]{16,}$/i', $c)) {
                $dataLikeHeaders++;
            } elseif (preg_match('/_\d+$/', $c)) {
                $base = preg_replace('/_\d+$/', '', $c);
                foreach ($columns as $x) {
                    if ($x !== $col && preg_replace('/_\d+$/', '', (string) $x) === $base) {
                        $dataLikeHeaders++;
                        break;
                    }
                }
            }
        }

        return $dataLikeHeaders >= 2;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>|null
     */
    private function inferHeaderLabelsWithoutLayout(array $columns, array $rows): ?array
    {
        if ($columns === [] || $rows === []) {
            return null;
        }

        $first = $rows[0];
        if (!is_array($first) || !$this->columnsMetadataLooksLikeRowData($columns, $first)) {
            return null;
        }

        $limit = min(3, count($rows));
        for ($i = 0; $i < $limit; $i++) {
            $row = $rows[$i];
            if (!is_array($row) || !$this->isProbableHeaderLabelRow($row, $columns)) {
                continue;
            }
            $out = [];
            foreach ($columns as $col) {
                $v = trim((string) ($row[$col] ?? ''));
                $out[] = ($v !== '' && $v !== $col) ? $v : $col;
            }

            return $out;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     */
    private function isProbableHeaderLabelRow(array $row, array $columns): bool
    {
        $diff = 0;
        $labelLike = 0;
        $checked = 0;
        foreach ($columns as $col) {
            $v = trim((string) ($row[$col] ?? ''));
            if ($v === '') {
                continue;
            }
            $checked++;
            if ($v !== $col) {
                $diff++;
            }
            $likeLabel = preg_match('/[\x{4e00}-\x{9fa5}a-zA-Z_]/u', $v)
                && strlen($v) <= 64
                && !preg_match('/^[0-9a-f]{20,}$/i', $v)
                && !preg_match('/^\d+(\.\d+)?$/', $v);
            if ($likeLabel && $v !== $col) {
                $labelLike++;
            }
        }

        return $checked >= 2
            && $diff >= max(2, (int) ceil($checked * 0.5))
            && $labelLike >= 2;
    }

    /**
     * @param  mixed  $rawRows
     * @param  list<string>  $columns
     * @param  list<array{field_code: string, field_name: string}>  $fieldPairs
     * @return list<array<string, mixed>>
     */
    private function normalizeRows($rawRows, array $columns, array $fieldPairs = []): array
    {
        if (!is_array($rawRows) || $rawRows === []) {
            return [];
        }
        $first = $rawRows[0] ?? null;
        if (PreviewRowNormalizer::isAssociativeShape($first)) {
            /** @var list<array<string, mixed>> $out */
            $out = [];
            foreach ($rawRows as $r) {
                $assoc = PreviewRowNormalizer::toAssociativeArray($r);
                if ($assoc === []) {
                    continue;
                }
                $out[] = $columns !== []
                    ? $this->remapAssocRowToColumns($assoc, $columns, $fieldPairs)
                    : array_map(static fn ($v) => $v, $assoc);
            }

            return $out;
        }
        if (is_array($first) && array_is_list($first)) {
            /** @var array<int, array<int, mixed>> $matrix */
            $matrix = $rawRows;
            $cols = $columns !== [] ? $columns : array_map(fn ($i) => 'column_' . ($i + 1), array_keys($matrix[0]));
            $out = [];
            foreach ($matrix as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $item = [];
                foreach ($cols as $idx => $name) {
                    $item[$name] = $row[$idx] ?? null;
                }
                $out[] = $item;
            }

            return $out;
        }

        return [];
    }

    /**
     * 将样例行（对象键可能是表头原文、field_code、或 field_name）统一为与 $columns 一致的键。
     *
     * @param  list<string>  $columns
     * @param  list<array{field_code: string, field_name: string}>  $fieldPairs
     * @return array<string, mixed>
     */
    private function remapAssocRowToColumns(array $r, array $columns, array $fieldPairs): array
    {
        $out = [];
        foreach ($columns as $col) {
            $val = null;
            $set = false;
            if (array_key_exists($col, $r)) {
                $val = $r[$col];
                $set = true;
            } else {
                foreach ($r as $k => $v) {
                    if (is_string($k) && trim($k) === trim($col)) {
                        $val = $v;
                        $set = true;
                        break;
                    }
                }
            }
            if (!$set) {
                foreach ($fieldPairs as $pair) {
                    $code = $pair['field_code'];
                    $name = $pair['field_name'];
                    if ($name === $col && array_key_exists($code, $r)) {
                        $val = $r[$code];
                        $set = true;
                        break;
                    }
                    if ($code === $col && array_key_exists($name, $r)) {
                        $val = $r[$name];
                        $set = true;
                        break;
                    }
                }
            }
            $out[$col] = $set ? $val : null;
        }

        return $out;
    }
}
