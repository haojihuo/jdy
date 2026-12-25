<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormDesignerDefinitionService;
use App\Domain\Forms\MessagePush\InvalidFormPushTaskStopper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 表单设计器定义保存：租户库 Mongo + MySQL。
 */
class FormDesignerDefinitionsController extends Controller
{
    public function __construct(
        private readonly FormDesignerDefinitionService $definitions,
        private readonly InvalidFormPushTaskStopper $pushTaskStopper,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required (header X-Company-Id)'], 422);
        }

        $createdBy = (int) $request->headers->get('X-User-Id', 5);
        if ($createdBy <= 0) {
            return response()->json(['message' => 'X-User-Id must be a positive integer when provided'], 422);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'schema' => 'required',
            'form_key' => 'sometimes|nullable|string|max:64',
        ]);

        $schema = $validated['schema'];
        if (is_string($schema)) {
            $decoded = json_decode($schema, true);
            if (! is_array($decoded)) {
                return response()->json(['message' => 'schema must be valid JSON object'], 422);
            }
            $schema = $decoded;
        }
        if (! is_array($schema)) {
            return response()->json(['message' => 'schema must be an object or JSON string'], 422);
        }
        if (! isset($schema['formSchema']) || ! is_array($schema['formSchema'])) {
            return response()->json(['message' => 'schema.formSchema is required'], 422);
        }
        if (! isset($schema['fieldSchema']) || ! is_array($schema['fieldSchema'])) {
            return response()->json(['message' => 'schema.fieldSchema must be an array'], 422);
        }

        $removedPushFieldKeys = [];
        $pushTaskCheckWarning = '';
        try {
            $previousId = $this->definitions->resolveLatestDefinitionId(
                $companyId, (int) $validated['system_id'], (int) $validated['column_id']
            );
            if ($previousId !== null) {
                $previous = $this->definitions->getRawSchema(
                    $companyId, $previousId, null, (int) $validated['system_id']
                );
                $removedPushFieldKeys = $this->pushTaskStopper->removedFieldKeys(
                    (array) ($previous['schema']['fieldSchema'] ?? []), $schema['fieldSchema']
                );
            }
        } catch (\Throwable $e) {
            // 无法算出具体删除字段时不能传空列表：新接口会将其解释为整表删除。
            $pushTaskCheckWarning = '表单已保存，但无法核对删除字段及关联推送任务，请检查任务状态';
            Log::warning('form_designer.push_task_previous_schema_check_failed', [
                'company_id' => $companyId, 'system_id' => $validated['system_id'],
                'column_id' => $validated['column_id'], 'error' => $e->getMessage(),
            ]);
        }

        try {
            $result = $this->definitions->store(
                $companyId,
                $createdBy,
                (int) $validated['system_id'],
                (int) $validated['column_id'],
                $schema,
                $validated['form_key'] ?? null
            );
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'save failed', 'error' => $e->getMessage()], 500);
        }

        // 只对当前表单的企业推送任务做失效核对；表单保存本身不因消息引擎故障回滚。
        if ($removedPushFieldKeys !== []) {
            $result['push_task_stop'] = $this->pushTaskStopper->stop(
                $companyId,
                (int) $validated['system_id'],
                (int) $validated['column_id'],
                $removedPushFieldKeys,
                (string) $request->header('Authorization', '')
            );
        } elseif ($pushTaskCheckWarning !== '') {
            $result['push_task_stop'] = [
                'stopped' => 0,
                'failed_task_ids' => [],
                'warning' => $pushTaskCheckWarning,
            ];
        }

        return response()->json($result, 201);
    }

    /**
     * 查看/编辑表单：返回原始 schema JSON。
     *
     * Query 三选一：
     * - definition_id
     * - mongo_object_id
     * - system_id + column_id（取该栏目最新保存的定义）
     */
    public function show(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required (header X-Company-Id)'], 422);
        }

        $definitionId = filter_var($request->query('definition_id'), FILTER_VALIDATE_INT);
        $mongoObjectId = $request->query('mongo_object_id');
        $systemId = filter_var($request->query('system_id'), FILTER_VALIDATE_INT);
        $columnId = filter_var($request->query('column_id'), FILTER_VALIDATE_INT);

        $hasDef = $definitionId !== false && $definitionId > 0;
        $hasMongo = is_string($mongoObjectId) && strlen(trim($mongoObjectId)) === 24;
        $hasSystem = $systemId !== false && $systemId > 0;
        $hasColumn = $columnId !== false && $columnId > 0;
        $hasColumnPair = $hasSystem && $hasColumn;
        $hasColumnPartial = ($hasSystem xor $hasColumn);

        if ($hasColumnPartial) {
            return response()->json(['message' => 'system_id and column_id must be provided together'], 422);
        }

        $modeCount = ($hasDef ? 1 : 0) + ($hasMongo ? 1 : 0) + ($hasColumnPair ? 1 : 0);
        if ($modeCount !== 1) {
            return response()->json([
                'message' => 'exactly one of definition_id, mongo_object_id, or (system_id + column_id) is required',
            ], 422);
        }

        $resolvedDefinitionId = $hasDef ? $definitionId : null;
        $mongoObjectIdValue = $hasMongo ? trim($mongoObjectId) : null;

        // 方案 B1：隔离模式下用 system_id 定位应用表/集合。
        // - (system_id + column_id) 查询模式：直接用查询参数 system_id；
        // - definition_id / mongo_object_id 模式：从 X-System-Id 头取隔离提示（开关关闭时为 0，回退旧单表）。
        $systemIdHeader = (int) $request->headers->get('X-System-Id', 0);
        $effectiveSystemId = $hasColumnPair ? (int) $systemId : $systemIdHeader;

        try {
            if ($hasColumnPair) {
                $resolvedId = $this->definitions->resolveLatestDefinitionId(
                    $companyId,
                    $systemId,
                    $columnId
                );
                if ($resolvedId === null || $resolvedId <= 0) {
                    return response()->json(['message' => 'definition not found'], 404);
                }
                $resolvedDefinitionId = $resolvedId;
                $mongoObjectIdValue = null;
            }

            $result = $this->definitions->getRawSchema($companyId, $resolvedDefinitionId, $mongoObjectIdValue, $effectiveSystemId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }
            if (str_contains($msg, 'not found') || str_contains($msg, 'missing')) {
                return response()->json(['message' => $msg], 404);
            }

            return response()->json(['message' => 'query failed', 'error' => $msg], 500);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'query failed', 'error' => $e->getMessage()], 500);
        }

        // jdy2-counter: 由系统加减的数，页面上只读；没有就不带这一项
        $computed = \App\Jdy2Counter\CounterGuard::fieldIds($companyId, (int) ($result['definition']['system_id'] ?? 0), (int) ($result['definition']['column_id'] ?? 0));

        return response()->json($result + ($computed === [] ? [] : ['counter_fields' => $computed]));
    }
}
