<?php

namespace App\Http\Controllers;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Services\DataFactory\Cube\CubeCatalogFieldSync;
use App\Services\DataFactory\Cube\CubeRegisteredFieldLabelSync;
use App\Services\Flow\DataSourcePreviewReader;
use App\Support\CompanyScope;
use App\Support\DataFactoryCompany;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use InvalidArgumentException;

class DataSourceController extends Controller
{
    public function __construct(
        private readonly DataSourcePreviewReader $previewReader,
        private readonly CubeRegisteredFieldLabelSync $cubeLabelSync,
        private readonly CubeCatalogFieldSync $catalogSync,
    ) {}

    /**
     * 数据源列表查询（MVP：用于前端选择数据源）。
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'source_type' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'integer', 'in:0,1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idOrFail($request);
        $perPage = (int) ($validated['per_page'] ?? 50);

        $query = DfDataSource::query()
            ->where('app_id', $appId)
            ->orderByDesc('id');
        CompanyScope::applyCompany($query, $companyId);

        if (!empty($validated['source_type'])) {
            $query->where('source_type', $validated['source_type']);
        }
        if (array_key_exists('status', $validated)) {
            $query->where('status', (int) $validated['status']);
        }

        $rows = $query->paginate($perPage);

        return response()->json([
            'ok' => true,
            'message' => "\u{6570}\u{636e}\u{6e90}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => collect($rows->items())->map(function (DfDataSource $x) {
                return array_merge([
                    'id' => $x->id,
                    'source_code' => $x->source_code,
                    'source_name' => $x->source_name,
                    'source_type' => $x->source_type,
                    'source_category' => $x->source_category,
                    'status' => $x->status,
                    'updated_at' => optional($x->updated_at)->toDateTimeString(),
                ], $this->cubeOriginPayload($x));
            })->values(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'last_page' => $rows->lastPage(),
            ],
        ]);
    }

    /**
     * CUBE origin path for list cards (system / group / menu). Empty for other source types.
     *
     * @return array{
     *   app_name?: string|null,
     *   app_code?: string|null,
     *   menu_name?: string|null,
     *   system_id?: int|null,
     *   column_id?: int|null,
     *   group_path?: list<string>,
     *   origin_path?: string|null
     * }
     */
    private function cubeOriginPayload(DfDataSource $source): array
    {
        if ((string) $source->source_type !== 'cube_menu') {
            return [];
        }
        $cfg = is_array($source->config_json) ? $source->config_json : [];
        $appName = trim((string) ($cfg['app_name'] ?? ''));
        $appCode = trim((string) ($cfg['app_code'] ?? ''));
        $menuName = trim((string) ($cfg['menu_name'] ?? ''));
        $groupPath = [];
        if (is_array($cfg['group_path'] ?? null)) {
            foreach ($cfg['group_path'] as $g) {
                $s = trim((string) $g);
                if ($s !== '') {
                    $groupPath[] = $s;
                }
            }
        }
        $parts = [];
        if ($appName !== '') {
            $parts[] = $appName;
        }
        foreach ($groupPath as $g) {
            $parts[] = $g;
        }
        if ($menuName !== '' && ($parts === [] || $parts[count($parts) - 1] !== $menuName)) {
            $parts[] = $menuName;
        }
        $systemId = (int) ($cfg['system_id'] ?? 0);
        $columnId = (int) ($cfg['column_id'] ?? 0);

        return [
            'app_name' => $appName !== '' ? $appName : null,
            'app_code' => $appCode !== '' ? $appCode : null,
            'menu_name' => $menuName !== '' ? $menuName : null,
            'system_id' => $systemId > 0 ? $systemId : null,
            'column_id' => $columnId > 0 ? $columnId : null,
            'group_path' => $groupPath,
            'origin_path' => $parts !== [] ? implode(' / ', $parts) : null,
        ];
    }

    /**
     * 测试接口：用于快速验证数据源控制器与 df_data_sources 访问是否正常。
     */
    public function test(Request $request)
    {
        $appId = $request->query('app_id');
        $companyId = DataFactoryCompany::idOrFail($request);
        $query = DfDataSource::query();
        CompanyScope::applyCompany($query, $companyId);

        if ($appId !== null && $appId !== '') {
            $query->where('app_id', (int) $appId);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{6570}\u{636e}\u{6e90}\u{670d}\u{52a1}\u{53ef}\u{7528}",
            'total' => $query->count(),
            'sample' => $query->orderByDesc('id')->limit(5)->get(),
        ]);
    }

    /**
     * 获取数据源字段列表（用于输入节点字段设置）。
     * cube_menu：field_name 与 CUBE 最新 label 对齐；文件/库仍读注册快照。
     */
    public function fields(Request $request, string $sourceCode)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);

        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idOrFail($request);
        $source = CompanyScope::findDataSourceOrFail($appId, $sourceCode, $companyId);
        $liveFields = $this->catalogSync->syncCatalog($source, $companyId);

        $object = DfDataSourceObject::query()
            ->where('data_source_id', $source->id)
            ->orderBy('id')
            ->first();

        $fields = collect();
        if ($object) {
            $models = DfDataSourceField::query()
                ->where('data_source_id', $source->id)
                ->where('object_id', $object->id)
                ->where('status', 1)
                ->orderBy('sort_no')
                ->orderBy('id')
                ->get();
            $pairs = [];
            foreach ($models as $field) {
                $pairs[] = [
                    'field_code' => (string) $field->field_code,
                    'field_name' => (string) $field->field_name,
                ];
            }
            $pairs = $this->cubeLabelSync->overlay($source, $companyId, $pairs, $liveFields);
            $liveNameByCode = [];
            foreach ($pairs as $pair) {
                $liveNameByCode[(string) $pair['field_code']] = (string) $pair['field_name'];
            }
            $fields = $models->map(function (DfDataSourceField $field) use ($source, $liveNameByCode) {
                $code = (string) $field->field_code;
                $row = [
                    'field_code' => $code,
                    'field_name' => $liveNameByCode[$code] ?? $field->field_name,
                    'field_type' => $field->field_type,
                    'original_name' => $field->field_code,
                    'is_nullable' => (int) $field->is_nullable,
                    'is_primary_key' => (int) $field->is_primary_key,
                    'sort_no' => (int) $field->sort_no,
                ];
                $tableType = $this->cubeFieldTableType($source, $code);
                if ($tableType !== null) {
                    $row['table_type'] = $tableType;
                }

                return $row;
            });
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{5b57}\u{6bb5}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => [
                'data_source_id' => $source->id,
                'source_code' => $source->source_code,
                'source_name' => $source->source_name,
                'source_type' => $source->source_type,
                'object_id' => $object?->id,
                'object_name' => $object?->object_name,
                'fields' => $fields,
            ],
        ]);
    }

    /**
     * 获取数据源预览数据（用于输入节点数据预览）。
     * 文件/库：列键为 field_name。CUBE：列键为 field_code，展示名在 preview_layout.column_display_names。
     */
    public function preview(Request $request, string $sourceCode)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);

        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $out = $this->previewReader->preview($appId, $sourceCode, $companyId);
            $source = CompanyScope::findDataSourceOrFail($appId, $sourceCode, $companyId);
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => __('common.data_source_not_found'),
                'data' => null,
            ], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ], 422);
        } catch (\RuntimeException $e) {
            $status = str_contains($e->getMessage(), '404') ? 404 : 502;

            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ], $status);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{9884}\u{89c8}\u{6570}\u{636e}\u{5df2}\u{83b7}\u{53d6}",
            'data' => [
                'data_source_id' => $source->id,
                'source_code' => $source->source_code,
                'source_name' => $source->source_name,
                'columns' => $out['columns'],
                'rows' => $out['rows'],
                'row_count' => count($out['rows']),
                'preview_layout' => $out['preview_layout'] ?? null,
            ],
        ]);
    }

    private function cubeFieldTableType(DfDataSource $source, string $fieldCode): ?string
    {
        if ((string) $source->source_type !== 'cube_menu') {
            return null;
        }
        $config = (array) ($source->config_json ?? []);
        $layout = is_array($config['preview_layout'] ?? null) ? $config['preview_layout'] : [];
        $types = is_array($layout['table_types'] ?? null) ? $layout['table_types'] : [];
        $t = $types[$fieldCode] ?? null;
        if ($t === 'sub' || $t === 'main') {
            return $t;
        }
        $sub = is_array($layout['sub_fields'] ?? null) ? $layout['sub_fields'] : [];
        if (in_array($fieldCode, $sub, true)) {
            return 'sub';
        }
        $main = is_array($layout['main_fields'] ?? null) ? $layout['main_fields'] : [];
        if (in_array($fieldCode, $main, true)) {
            return 'main';
        }

        return null;
    }
}

