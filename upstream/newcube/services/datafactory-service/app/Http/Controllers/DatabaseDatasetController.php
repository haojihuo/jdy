<?php

namespace App\Http\Controllers;

use App\Services\DataFactory\DatabaseDatasetService;
use App\Support\DataFactoryCompany;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * 创建数据库类型数据集（同步注册 df_data_sources 供输入节点）。
 */
class DatabaseDatasetController extends Controller
{
    public function __construct(
        private readonly DatabaseDatasetService $datasets,
    ) {}

    public function store(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'dataset_name' => ['required', 'string', 'max:128'],
            'connection_id' => ['required', 'integer', 'min:1'],
            'database_name' => ['required', 'string', 'max:128'],
            'table_name' => ['required', 'string', 'max:128'],
            'sync_mode' => ['nullable', 'string', 'max:32'],
            'fields' => ['required', 'array', 'min:1'],
            'fields.*.source_column_name' => ['required_without:fields.*.column_name', 'string', 'max:128'],
            'fields.*.column_name' => ['nullable', 'string', 'max:128'],
            'fields.*.field_name' => ['nullable', 'string', 'max:128'],
            'fields.*.field_code' => ['nullable', 'string', 'max:64'],
            'fields.*.field_type' => ['nullable', 'string', 'max:64'],
        ]);

        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $result = $this->datasets->createDatabaseDataset($appId, $companyId, $validated);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => '创建数据集失败：'.$e->getMessage(),
                'data' => null,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{6570}\u{636e}\u{5e93}\u{6570}\u{636e}\u{96c6}\u{5df2}\u{521b}\u{5efa}",
            'data' => $result,
        ], 201);
    }
}
