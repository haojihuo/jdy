<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormDesignerDataSourceService;
use App\Domain\Forms\FormDesignerDisplayFieldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 表单设计器「选择数据」：数据源列表（当前系统下的表单栏目）。
 */
class FormDesignerDataSourcesController extends Controller
{
    public function __construct(
        private readonly FormDesignerDataSourceService $dataSources,
        private readonly FormDesignerDisplayFieldService $displayFieldService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required (header X-Company-Id)'], 422);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'category' => 'sometimes|string|in:form',
            'q' => 'sometimes|nullable|string|max:100',
            'exclude_column_id' => 'sometimes|nullable|integer|min:1',
        ]);

        $category = (string) ($validated['category'] ?? 'form');
        if ($category !== 'form') {
            return response()->json(['message' => 'only category=form is supported'], 422);
        }

        try {
            $result = $this->dataSources->listFormSources(
                $companyId,
                (int) $validated['system_id'],
                isset($validated['q']) ? (string) $validated['q'] : null,
                isset($validated['exclude_column_id']) ? (int) $validated['exclude_column_id'] : null
            );
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'disabled')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'query failed', 'error' => $e->getMessage()], 500);
        }

        return response()->json($result);
    }

    /**
     * 选择数据：数据源表单的显示字段列表（含子表缩进层级）。
     */
    public function displayFields(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required (header X-Company-Id)'], 422);
        }

        $validated = $request->validate([
            'definition_id' => 'sometimes|integer|min:1',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
            'require_active_column' => 'sometimes|boolean',
        ]);

        $definitionId = isset($validated['definition_id']) ? (int) $validated['definition_id'] : null;
        $systemId = isset($validated['system_id']) ? (int) $validated['system_id'] : null;
        $columnId = isset($validated['column_id']) ? (int) $validated['column_id'] : null;

        // 方案 B1：definition_id 单独模式下用 X-System-Id 头补全隔离标识（用于定位 system_{appId}_* 应用表）。
        // 开关关闭或未携带时为 0，回退旧单表，行为不变；不影响 (system_id + column_id) 查询模式。
        if ($systemId === null) {
            $headerSystemId = (int) $request->headers->get('X-System-Id', 0);
            if ($headerSystemId > 0) {
                $systemId = $headerSystemId;
            }
        }

        if ($definitionId === null && ($systemId === null || $columnId === null)) {
            return response()->json([
                'message' => 'definition_id or (system_id and column_id) is required',
            ], 422);
        }

        try {
            $result = $this->displayFieldService->listDisplayFields(
                $companyId,
                $definitionId,
                $systemId,
                $columnId,
                (bool) ($validated['require_active_column'] ?? false)
            );
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if ($msg === FormDesignerDisplayFieldService::ERR_SOURCE_COLUMN_DELETED) {
                return response()->json([
                    'code' => 'SOURCE_FORM_DELETED',
                    'message' => '数据源表单已删除',
                ], 404);
            }
            if ($msg === 'definition not found' || $msg === 'schema not found') {
                return response()->json(['message' => $msg], 404);
            }
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'query failed', 'error' => $e->getMessage()], 500);
        }

        return response()->json($result);
    }
}
