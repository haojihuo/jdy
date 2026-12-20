<?php

namespace App\Http\Controllers;

use App\Services\DataFactory\Cube\CubeDataSourceAdapter;
use App\Services\DataFactory\Cube\CubeDataSourceRegistrationService;
use App\Support\DataFactoryCompany;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * Browse CUBE apps/columns and register cube_menu data sources.
 */
class CubeDataSourceController extends Controller
{
    public function __construct(
        private readonly CubeDataSourceAdapter $adapter,
        private readonly CubeDataSourceRegistrationService $registration,
    ) {}

    public function apps(Request $request)
    {
        $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $rows = $this->adapter->getApps($companyId);
        } catch (RuntimeException $e) {
            return $this->upstreamFail($e);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{5e94}\u{7528}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => $rows,
        ]);
    }

    public function menus(Request $request, int $appId)
    {
        $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $rows = $this->adapter->getMenus($companyId, $appId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (RuntimeException $e) {
            return $this->upstreamFail($e);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{680f}\u{76ee}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => $rows,
        ]);
    }

    public function fields(Request $request, int $menuId)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'system_id' => ['required', 'integer', 'min:1'],
        ]);
        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $meta = $this->adapter->getFields($companyId, (int) $validated['system_id'], $menuId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (RuntimeException $e) {
            return $this->upstreamFail($e);
        }

        $fields = [];
        foreach ($meta['fields'] as $f) {
            $fields[] = [
                'field_code' => $f['field_code'],
                'field_name' => $f['field_name'],
                'field_type' => $f['field_type'],
                'original_name' => $f['original_name'],
                'table_type' => $f['table_type'] ?? 'main',
                'subform_id' => $f['subform_id'] ?? null,
                'subform_code' => $f['subform_code'] ?? null,
                'subform_name' => $f['subform_name'] ?? null,
            ];
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{5b57}\u{6bb5}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => [
                'system_id' => $meta['system_id'],
                'column_id' => $meta['column_id'],
                'definition_id' => $meta['definition_id'],
                'form_title' => $meta['form_title'],
                'fields' => $fields,
            ],
        ]);
    }

    public function preview(Request $request, int $menuId)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'system_id' => ['required', 'integer', 'min:1'],
            'field_codes' => ['nullable', 'array'],
            'field_codes.*' => ['string', 'max:128'],
        ]);
        $companyId = DataFactoryCompany::idOrFail($request);
        $fieldCodes = isset($validated['field_codes']) && is_array($validated['field_codes'])
            ? array_values(array_map('strval', $validated['field_codes']))
            : null;

        try {
            $out = $this->adapter->preview(
                $companyId,
                (int) $validated['system_id'],
                $menuId,
                $fieldCodes,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (RuntimeException $e) {
            return $this->upstreamFail($e);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{9884}\u{89c8}\u{6570}\u{636e}\u{5df2}\u{83b7}\u{53d6}",
            'data' => $out,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'dataset_name' => ['nullable', 'string', 'max:128'],
            'app_name' => ['nullable', 'string', 'max:128'],
            'app_code' => ['nullable', 'string', 'max:64'],
            'menu_name' => ['nullable', 'string', 'max:128'],
            'group_path' => ['nullable', 'array', 'max:8'],
            'group_path.*' => ['nullable', 'string', 'max:128'],
            'fields' => ['nullable', 'array'],
            'fields.*.field_code' => ['required_without:fields.*.source_column_name', 'string', 'max:128'],
            'fields.*.source_column_name' => ['nullable', 'string', 'max:128'],
            'fields.*.field_name' => ['nullable', 'string', 'max:128'],
            'fields.*.field_type' => ['nullable', 'string', 'max:64'],
        ]);

        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $result = $this->registration->register($appId, $companyId, $validated);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (RuntimeException $e) {
            return $this->upstreamFail($e);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => "\u{6ce8}\u{518c}\u{5931}\u{8d25}\uff1a".$e->getMessage(),
                'data' => null,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "CUBE \u{6570}\u{636e}\u{6e90}\u{5df2}\u{6ce8}\u{518c}",
            'data' => $result,
        ], 201);
    }

    private function upstreamFail(RuntimeException $e)
    {
        $status = str_contains($e->getMessage(), '404') ? 404 : 502;

        return response()->json([
            'ok' => false,
            'message' => $e->getMessage(),
            'data' => null,
        ], $status);
    }
}
