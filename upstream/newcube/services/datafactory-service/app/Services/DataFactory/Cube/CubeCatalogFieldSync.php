<?php

namespace App\Services\DataFactory\Cube;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Append newly appeared CUBE fields before a catalog or preview read.
 * One live definition fetch is shared with the label overlay.
 */
final class CubeCatalogFieldSync
{
    public function __construct(private readonly CubeDataSourceAdapter $adapter) {}

    /**
     * @return list<array<string, mixed>>|null live fields when this request fetched them; null when this source is not synced
     */
    public function syncCatalog(DfDataSource $source, ?int $companyId): ?array
    {
        if ((string) $source->source_type !== 'cube_menu') {
            return null;
        }

        $config = is_array($source->config_json) ? $source->config_json : [];
        $systemId = (int) ($config['system_id'] ?? 0);
        $columnId = (int) ($config['column_id'] ?? 0);
        $cid = $companyId ?? (int) ($source->company_id ?? 0);
        if ($systemId <= 0 || $columnId <= 0 || $cid <= 0 || (int) $source->id < 1) {
            return null;
        }

        try {
            $meta = $this->adapter->getFields($cid, $systemId, $columnId);
        } catch (Throwable) {
            return null;
        }
        $live = [];
        foreach ($meta['fields'] ?? [] as $field) {
            if (is_array($field)) {
                $live[] = $field;
            }
        }

        $this->persist($source, $cid, $live);

        return $live;
    }

    /**
     * @param  list<array<string, mixed>>  $liveFields
     */
    private function persist(DfDataSource $source, int $companyId, array $liveFields): void
    {
        DB::transaction(function () use ($source, $companyId, $liveFields): void {
            $locked = DfDataSource::query()
                ->whereKey($source->id)
                ->where('company_id', $companyId)
                ->where('source_type', 'cube_menu')
                ->lockForUpdate()
                ->first();
            if (! $locked) {
                return;
            }

            $config = is_array($locked->config_json) ? $locked->config_json : [];
            $seen = null;
            if (array_key_exists('catalog_seen_codes', $config) && is_array($config['catalog_seen_codes'])) {
                $seen = array_values($config['catalog_seen_codes']);
            }
            $bound = isset($config['subform_id']) ? (string) $config['subform_id'] : null;
            $layout = is_array($config['preview_layout'] ?? null) ? $config['preview_layout'] : [];

            $object = DfDataSourceObject::query()
                ->where('data_source_id', $locked->id)
                ->orderBy('id')
                ->first();
            $stored = [];
            if ($object) {
                $rows = DfDataSourceField::query()
                    ->where('data_source_id', $locked->id)
                    ->where('object_id', $object->id)
                    ->orderBy('sort_no')
                    ->orderBy('id')
                    ->get(['field_code', 'sort_no']);
                foreach ($rows as $row) {
                    $stored[] = [
                        'field_code' => (string) $row->field_code,
                        'sort_no' => (int) $row->sort_no,
                    ];
                }
            }

            $plan = CubeCatalogFieldPlan::decide(
                'cube_menu',
                $stored,
                $seen,
                $liveFields,
                $bound,
                $layout,
            );
            if ($plan['inserts'] === [] && $plan['catalog_seen_codes'] === $seen && $plan['preview_layout'] === $layout) {
                return;
            }
            if (! $object && $plan['inserts'] !== []) {
                return;
            }

            foreach ($plan['inserts'] as $row) {
                if (! $object) {
                    break;
                }
                try {
                    DfDataSourceField::query()->create([
                        'tenant_id' => null,
                        'company_id' => (int) ($locked->company_id ?? $companyId),
                        'app_id' => (int) $locked->app_id,
                        'data_source_id' => $locked->id,
                        'object_id' => $object->id,
                        'field_code' => $row['field_code'],
                        'field_name' => $row['field_name'],
                        'field_type' => $row['field_type'],
                        'is_nullable' => 1,
                        'sort_no' => $row['sort_no'],
                        'status' => 1,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    continue;
                } catch (QueryException $e) {
                    $sqlState = (string) ($e->errorInfo[0] ?? '');
                    $driverCode = (int) ($e->errorInfo[1] ?? 0);
                    if ($sqlState === '23000' || $driverCode === 1062) {
                        continue;
                    }
                    throw $e;
                }
            }

            $config['catalog_seen_codes'] = $plan['catalog_seen_codes'];
            $config['preview_layout'] = $plan['preview_layout'];
            $locked->config_json = $config;
            $locked->save();
            $source->config_json = $config;
        });
    }
}
