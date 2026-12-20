<?php

namespace App\Services\DataFactory\Cube;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Services\Cache\DataFactoryCacheService;
use App\Support\CompanyScope;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Upsert df_data_sources for a CUBE column. Metadata only; no business rows.
 */
final class CubeDataSourceRegistrationService
{
    public function __construct(
        private readonly CubeDataSourceAdapter $adapter,
        private readonly DataFactoryCacheService $cache,
    ) {}

    /**
     * @param  array{
     *   system_id: int,
     *   column_id: int,
     *   dataset_name?: string,
     *   app_name?: string,
     *   app_code?: string,
     *   menu_name?: string,
     *   group_path?: list<string>,
     *   fields?: list<array{field_code?: string, field_name?: string, field_type?: string}>
     * }  $input
     * @return array<string, mixed>
     */
    public function register(int $appId, ?int $companyId, array $input): array
    {
        $systemId = (int) ($input['system_id'] ?? 0);
        $columnId = (int) ($input['column_id'] ?? 0);
        if ($systemId <= 0 || $columnId <= 0) {
            throw new InvalidArgumentException('system_id and column_id are required');
        }
        if ($companyId === null || $companyId <= 0) {
            throw new InvalidArgumentException('company_id is required');
        }

        $meta = $this->adapter->getFields($companyId, $systemId, $columnId);
        $available = $meta['fields'];
        if ($available === []) {
            throw new InvalidArgumentException("\u{8be5}\u{680f}\u{76ee}\u{6ca1}\u{6709}\u{53ef}\u{7528}\u{5b57}\u{6bb5}");
        }

        $requested = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $normalized = $this->normalizeFields($available, $requested);
        if ($normalized === []) {
            throw new InvalidArgumentException("\u{8bf7}\u{81f3}\u{5c11}\u{9009}\u{62e9}\u{4e00}\u{4e2a}\u{5b57}\u{6bb5}");
        }

        $appName = trim((string) ($input['app_name'] ?? ''));
        $appCode = trim((string) ($input['app_code'] ?? ''));
        $menuName = trim((string) ($input['menu_name'] ?? ''));
        if ($menuName === '') {
            $menuName = trim((string) ($meta['form_title'] ?? ''));
        }
        $datasetName = trim((string) ($input['dataset_name'] ?? ''));
        if ($datasetName === '') {
            $datasetName = $menuName !== '' ? $menuName : ('cube_'.$systemId.'_'.$columnId);
        }
        $groupPath = [];
        if (is_array($input['group_path'] ?? null)) {
            foreach ($input['group_path'] as $g) {
                $s = trim((string) $g);
                if ($s !== '') {
                    $groupPath[] = $s;
                }
                if (count($groupPath) >= 8) {
                    break;
                }
            }
        }

        $sourceCode = $this->buildSourceCode($systemId, $columnId, $normalized);
        $subformId = $this->selectedSubformId($normalized);
        $configJson = [
            'system_id' => $systemId,
            'column_id' => $columnId,
            'definition_id' => $meta['definition_id'],
            'app_name' => $appName,
            'app_code' => $appCode,
            'menu_name' => $menuName,
            'group_path' => $groupPath,
            'subform_id' => $subformId,
            'preview_layout' => $this->buildPreviewLayout($normalized),
            'catalog_seen_codes' => CubeCatalogFieldPlan::registrationSeenCodes($available, $subformId),
        ];

        $result = DB::transaction(function () use (
            $appId,
            $companyId,
            $sourceCode,
            $datasetName,
            $configJson,
            $normalized,
            $columnId,
        ) {
            $existing = CompanyScope::findDataSource($appId, $sourceCode, $companyId);
            if ($existing) {
                $existing->update([
                    'source_name' => $datasetName,
                    'source_type' => 'cube_menu',
                    'source_category' => 'platform',
                    'connection_type' => 'api',
                    'config_json' => $configJson,
                    'status' => 1,
                ]);
                $dataSource = $existing;
            } else {
                $dataSource = DfDataSource::query()->create([
                    'tenant_id' => null,
                    'company_id' => $companyId,
                    'app_id' => $appId,
                    'source_code' => $sourceCode,
                    'source_name' => $datasetName,
                    'source_type' => 'cube_menu',
                    'source_category' => 'platform',
                    'connection_type' => 'api',
                    'config_json' => $configJson,
                    'status' => 1,
                ]);
            }

            $object = DfDataSourceObject::query()
                ->where('data_source_id', $dataSource->id)
                ->orderBy('id')
                ->first();
            if ($object) {
                $object->update([
                    'object_name' => $datasetName,
                    'origin_name' => 'column_'.$columnId,
                    'status' => 1,
                ]);
            } else {
                $object = DfDataSourceObject::query()->create([
                    'tenant_id' => null,
                    'company_id' => $companyId,
                    'app_id' => $appId,
                    'data_source_id' => $dataSource->id,
                    'object_code' => 'cube_main',
                    'object_name' => $datasetName,
                    'object_type' => 'api_resource',
                    'origin_name' => 'column_'.$columnId,
                    'schema_name' => null,
                    'status' => 1,
                ]);
            }

            DfDataSourceField::query()
                ->where('data_source_id', $dataSource->id)
                ->delete();

            foreach ($normalized as $i => $f) {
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
                    'sort_no' => $i,
                    'status' => 1,
                ]);
            }

            return [
                'source_code' => $dataSource->source_code,
                'source_name' => $dataSource->source_name,
                'data_source_id' => $dataSource->id,
                'field_count' => count($normalized),
                'system_id' => $configJson['system_id'],
                'column_id' => $configJson['column_id'],
            ];
        });

        $this->cache->forgetSourceAll($appId, $sourceCode, $companyId);

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $available
     * @param  list<mixed>  $requested
     * @return list<array<string, mixed>>
     */
    private function normalizeFields(array $available, array $requested): array
    {
        $byCode = [];
        foreach ($available as $f) {
            $byCode[$f['field_code']] = $f;
        }

        if ($requested === []) {
            $out = [];
            foreach ($this->limitToSingleSubform($available) as $f) {
                $out[] = $this->projectField($f);
            }

            return $out;
        }

        $out = [];
        $seen = [];
        foreach ($requested as $row) {
            if (! is_array($row)) {
                continue;
            }
            $code = trim((string) ($row['field_code'] ?? $row['source_column_name'] ?? ''));
            if ($code === '' || isset($seen[$code]) || ! isset($byCode[$code])) {
                continue;
            }
            $seen[$code] = true;
            $out[] = $this->projectField($byCode[$code]);
        }

        $this->assertSingleSubform($out);

        return $out;
    }

    /**
     * Unique per column x (no subform | one subform id). Max 64 chars.
     *
     * @param  list<array<string, mixed>>  $fields
     */
    private function buildSourceCode(int $systemId, int $columnId, array $fields): string
    {
        $base = 'cube_'.$systemId.'_'.$columnId;
        $subId = $this->selectedSubformId($fields);
        if ($subId === null) {
            return substr($base, 0, 64);
        }
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '', $subId) ?? '';
        if ($safe === '') {
            $safe = substr(md5($subId), 0, 8);
        }
        $code = $base.'_'.$safe;
        if (strlen($code) <= 64) {
            return $code;
        }
        $hash = substr(md5($subId), 0, 8);

        return substr($base, 0, max(1, 64 - 9)).'_'.$hash;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    private function selectedSubformId(array $fields): ?string
    {
        foreach ($fields as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                continue;
            }
            $id = trim((string) ($f['subform_id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return null;
    }

    /**
     * Keep main fields plus children of the first subform only.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function limitToSingleSubform(array $fields): array
    {
        $keepId = null;
        foreach ($fields as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                continue;
            }
            $id = trim((string) ($f['subform_id'] ?? ''));
            if ($id !== '') {
                $keepId = $id;
                break;
            }
        }
        $out = [];
        foreach ($fields as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                $out[] = $f;
                continue;
            }
            if ($keepId !== null && trim((string) ($f['subform_id'] ?? '')) === $keepId) {
                $out[] = $f;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    private function assertSingleSubform(array $fields): void
    {
        $ids = [];
        foreach ($fields as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                continue;
            }
            $id = trim((string) ($f['subform_id'] ?? ''));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        if (count($ids) > 1) {
            throw new InvalidArgumentException("\u{540c}\u{4e00}\u{6570}\u{636e}\u{96c6}\u{53ea}\u{80fd}\u{9009}\u{62e9}\u{4e00}\u{5f20}\u{5b50}\u{8868}");
        }
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function projectField(array $f): array
    {
        return [
            'field_code' => $f['field_code'],
            'field_name' => $f['field_name'],
            'field_type' => $f['field_type'],
            'table_type' => ($f['table_type'] ?? 'main') === 'sub' ? 'sub' : 'main',
            'subform_id' => $f['subform_id'] ?? null,
            'subform_code' => $f['subform_code'] ?? null,
            'subform_name' => $f['subform_name'] ?? null,
            'original_name' => $f['original_name'] ?? $f['field_code'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function buildPreviewLayout(array $fields): array
    {
        $names = [];
        $codes = [];
        $main = [];
        $sub = [];
        $display = [];
        $types = [];
        foreach ($fields as $f) {
            $code = (string) $f['field_code'];
            $name = (string) $f['field_name'];
            $codes[] = $code;
            $names[] = $name;
            $display[$code] = $name;
            $isSub = ($f['table_type'] ?? 'main') === 'sub';
            $types[$code] = $isSub ? 'sub' : 'main';
            if ($isSub) {
                $sub[] = $code;
            } else {
                $main[] = $code;
            }
        }

        return [
            'header_rows' => [$names],
            'header_merges' => [],
            'rowspan_columns' => $main,
            'column_keys' => $codes,
            'column_display_names' => $display,
            'main_fields' => $main,
            'sub_fields' => $sub,
            'expanded' => $sub !== [],
            'table_types' => $types,
        ];
    }
}
