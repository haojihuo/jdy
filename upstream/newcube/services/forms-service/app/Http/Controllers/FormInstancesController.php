<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormInstanceQueryService;
use App\Domain\Forms\FormInstanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 表单实例提交：按 definition_id 保存用户填写数据（含子表）。
 */
class FormInstancesController extends Controller
{
    public function __construct(
        private readonly FormInstanceService $instances,
        private readonly FormInstanceQueryService $instanceQueries
    ) {}

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $createdBy = (int) $request->headers->get('X-User-Id', 5);
        if ($createdBy <= 0) {
            return response()->json(['message' => 'X-User-Id must be a positive integer when provided'], 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'submit_mode' => 'required|string|in:draft,submit',
            // 表单只有子表时主表没有字段，root_values 为空对象，必须传但允许为空
            'root_values' => 'present|array',
            'subform_values' => 'sometimes|array',
        ]);

        $subformValues = $validated['subform_values'] ?? [];

        try {
            $access = $this->parseAccessFromRequest($request);
            if ($access !== null && ! ($access['can_create'] ?? false)) {
                return response()->json(['message' => '你现在没有这张表单的填写权限，内容没有提交。需要填写请联系管理员', 'code' => 'INSTANCE_CREATE_DENIED'], 403);
            }
            $request->attributes->set(\App\Jdy2\SubmitGuard::REQUEST_FLAG, true); // jdy2-g1: page submit (store)
            $result = $this->instances->store(
                $companyId,
                $createdBy,
                (int) $validated['definition_id'],
                (string) $validated['submit_mode'],
                (array) $validated['root_values'],
                is_array($subformValues) ? $subformValues : [],
                // 方案 B1：隔离模式下用 X-System-Id 定位应用表/集合（开关关闭时为 0，回退旧单表）
                (int) $request->headers->get('X-System-Id', 0)
            );
        } catch (\App\Jdy2Counter\CounterRejected $e) { // jdy2-counter
            return $e->toResponse();
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\App\Jdy2\SubmitGuardFailed $e) { // jdy2-g1: submit guard response
            return $e->toResponse();
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['code' => 'SAVE_FAILED', 'message' => __('common.save_failed')], 500); // jdy2-xb: no internals (store)
        }

        return response()->json($result, 201);
    }

    /**
     * 数据管理：表单实例主列表（分页）。子表列仅返回 line_count，前端用图标触发子表列表接口。
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'include_subform_values' => 'sometimes|boolean',
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 20);

        try {
            $result = $this->instances->listInstances(
                $companyId,
                (int) $validated['definition_id'],
                $page,
                $perPage,
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request),
                $request->boolean('include_subform_values')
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
            report($e); return response()->json(['message' => 'query failed'], 500); // jdy2-xb: no internals (query failed)
        }

        return response()->json($result);
    }

    /**
     * 按表单字段查询实例（筛选 / 关键词 / 排序 / 分页均在 Mongo 侧完成）。
     *
     * 与 index 的分工：index 服务数据管理列表，在 MySQL 索引表分页、只能按 created_at 排序；
     * 本接口供需要按字段条件取数的场景（如选择数据取数器）使用，走 Mongo 查询。
     * 数据可见范围与 index 完全一致：同样消费网关下发的 X-Form-* 权限头。
     */
    public function query(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'field_ids' => 'sometimes|array',
            'field_ids.*' => 'required|string|max:128',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'status' => 'sometimes|nullable|string|max:32',
            'sort_field' => 'sometimes|nullable|string|max:128',
            'sort_order' => 'sometimes|nullable|string|in:asc,desc',
            'with_subform_counts' => 'sometimes|boolean',
            'with_status_counts' => 'sometimes|boolean',
            'filter_match_mode' => 'sometimes|nullable|string|in:all,any',
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.match_target' => 'sometimes|string|in:raw,display',
            'filters.*.value' => 'sometimes|nullable',
            'keyword' => 'sometimes|nullable|string|max:128',
            'keyword_field_ids' => 'sometimes|array',
            'keyword_field_ids.*' => 'required|string|max:128',
            'field_types' => 'sometimes|array',
            'field_types.*' => 'string|max:64',
            'subform_specs' => 'sometimes|array',
            'subform_specs.*.container_code' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.container_field_id' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.value_keys' => 'required_with:subform_specs|array|min:1',
            'subform_specs.*.value_keys.*' => 'required|string|max:128',
        ]);

        try {
            $result = $this->instanceQueries->queryPage([
                'company_id' => $companyId,
                'system_id' => (int) $request->headers->get('X-System-Id', 0),
                'definition_id' => (int) $validated['definition_id'],
                'field_ids' => array_values($validated['field_ids'] ?? []),
                'page' => (int) ($validated['page'] ?? 1),
                'per_page' => (int) ($validated['per_page'] ?? 20),
                'status' => trim((string) ($validated['status'] ?? '')),
                'sort_field' => trim((string) ($validated['sort_field'] ?? '')),
                'sort_order' => (string) ($validated['sort_order'] ?? 'asc'),
                'with_subform_counts' => (bool) ($validated['with_subform_counts'] ?? false),
                'with_status_counts' => (bool) ($validated['with_status_counts'] ?? false),
                'filters' => is_array($validated['filters'] ?? null) ? $validated['filters'] : [],
                'filter_match_mode' => (string) ($validated['filter_match_mode'] ?? 'all'),
                'keyword' => trim((string) ($validated['keyword'] ?? '')),
                'keyword_field_ids' => array_values($validated['keyword_field_ids'] ?? []),
                'field_types' => is_array($validated['field_types'] ?? null) ? $validated['field_types'] : [],
                'subform_specs' => is_array($validated['subform_specs'] ?? null) ? $validated['subform_specs'] : [],
                'access' => $this->parseAccessFromRequest($request),
            ]);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (in_array($msg, [
                'mongodb extension not installed',
                'mongodb extension not installed or mongodb disabled',
                'tenant mode disabled for this service',
            ], true)) {
                return response()->json(['message' => $msg], 503);
            }
            if ($msg === 'definition missing mongo_object_id' || $msg === 'schema not found') {
                return response()->json(['message' => $msg], 404);
            }
            if ($msg === 'schema fieldSchema must be an array') {
                return response()->json(['message' => $msg], 422);
            }
            if ($msg === 'percent display schema unavailable') {
                Log::error('percent display schema unavailable', [
                    'exception' => $e->getPrevious() ?? $e,
                ]);

                return response()->json(['message' => 'percent display schema unavailable'], 503);
            }

            Log::error('form instance query failed', ['exception' => $e]);

            return response()->json(['message' => 'query failed'], 500);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('form instance query failed', ['exception' => $e]);

            return response()->json(['message' => 'query failed'], 500);
        }

        return response()->json($result);
    }

    /**
     * 单条实例详情（与 POST root_values / subform_values 对齐，供查看与编辑回显）。
     */
    public function detail(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
        ]);

        try {
            $result = $this->instances->getInstanceDetail(
                $companyId,
                (int) $validated['definition_id'],
                (string) $validated['mongo_instance_id'],
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request)
            );
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if ($msg === 'instance access denied') {
                return \Newcube\Nacos\Api\ApiError::json('FORBIDDEN', 'api.forbidden', 403);
            }
            if ($msg === 'instance not found') {
                return \Newcube\Nacos\Api\ApiError::json('INSTANCE_NOT_FOUND', 'common.instance_not_found', 404);
            }
            if (str_contains($msg, 'exceeds detail limit')) {
                return response()->json(['message' => $msg], 422);
            }
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['message' => 'query failed'], 500); // jdy2-xb: no internals (query failed)
        }

        return response()->json($result);
    }

    /**
     * 数据管理：单个子表字段的行分页（弹窗列表）。
     */
    public function subformLines(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'subform_field_id' => 'required|string|min:1|max:128',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:500',
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 20);

        try {
            $result = $this->instances->listSubformLines(
                $companyId,
                (int) $validated['definition_id'],
                (string) $validated['mongo_instance_id'],
                (string) $validated['subform_field_id'],
                $page,
                $perPage,
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request)
            );
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if ($msg === 'instance not found' || $msg === 'instance access denied') {
                return response()->json(
                    ['message' => $msg],
                    $msg === 'instance access denied' ? 403 : 404
                );
            }
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['message' => 'query failed'], 500); // jdy2-xb: no internals (query failed)
        }

        return response()->json($result);
    }

    public function update(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'root_values' => 'sometimes|array',
            'subform_values' => 'sometimes|array',
            'submit_mode' => 'sometimes|string|in:draft,submit',
            'expected_updated_at' => 'sometimes|nullable|string|max:64',
            'base_values' => 'sometimes|nullable|array', // jdy2-base: field base
            'base_subform_values' => 'sometimes|nullable|array',
        ]);

        try {
            $request->attributes->set(\App\Jdy2\SubmitGuard::REQUEST_FLAG, true); // jdy2-g1: page submit (update)
            $result = $this->instances->updateInstance(
                $companyId,
                (int) $validated['definition_id'],
                (string) $validated['mongo_instance_id'],
                array_key_exists('root_values', $validated) ? (array) $validated['root_values'] : null,
                array_key_exists('subform_values', $validated) ? (array) $validated['subform_values'] : null,
                isset($validated['submit_mode']) ? (string) $validated['submit_mode'] : null,
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request),
                (int) $request->headers->get('X-User-Id', 0),
                isset($validated['expected_updated_at']) ? (string) $validated['expected_updated_at'] : null,
                ...(isset($validated['base_values']) || isset($validated['base_subform_values']) ? [new \App\Jdy2\FieldBase($validated['base_values'] ?? null, $validated['base_subform_values'] ?? null)] : []) // jdy2-base: field base，没带旧值就和原来一模一样
            );
        } catch (\RuntimeException $e) {
            return $this->mapInstanceException($e);
        } catch (\App\Jdy2\SubmitGuardFailed $e) { // jdy2-g1: submit guard response
            return $e->toResponse();
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['message' => 'update failed'], 500); // jdy2-xb: no internals (update failed)
        }

        return response()->json($result);
    }

    public function destroy(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
        ]);

        try {
            $this->instances->deleteInstance(
                $companyId,
                (int) $validated['definition_id'],
                (string) $validated['mongo_instance_id'],
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request)
            );
        } catch (\RuntimeException $e) {
            return $this->mapInstanceException($e);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['message' => 'delete failed'], 500); // jdy2-xb: no internals (delete failed)
        }

        return response()->json(['message' => 'deleted', 'mongo_instance_id' => $validated['mongo_instance_id']]);
    }

    public function storeSubformLine(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $createdBy = (int) $request->headers->get('X-User-Id', 5);
        if ($createdBy <= 0) {
            return response()->json(['message' => 'X-User-Id must be a positive integer when provided'], 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'subform_field_id' => 'required|string|min:1|max:128',
            'values' => 'required|array',
        ]);

        try {
            $result = $this->instances->addSubformLine(
                $companyId,
                $createdBy,
                (int) $validated['definition_id'],
                (string) $validated['mongo_instance_id'],
                (string) $validated['subform_field_id'],
                (array) $validated['values'],
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request)
            );
        } catch (\RuntimeException $e) {
            return $this->mapInstanceException($e);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['message' => 'save subform line failed'], 500); // jdy2-xb: no internals (save subform line failed)
        }

        return response()->json($result, 201);
    }

    public function updateSubformLine(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'mongo_line_id' => 'required|string|size:24',
            'values' => 'required|array',
        ]);

        try {
            $result = $this->instances->updateSubformLine(
                $companyId,
                (int) $validated['definition_id'],
                (string) $validated['mongo_instance_id'],
                (string) $validated['mongo_line_id'],
                (array) $validated['values'],
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request),
                (int) $request->headers->get('X-User-Id', 0)
            );
        } catch (\RuntimeException $e) {
            return $this->mapInstanceException($e);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['message' => 'update subform line failed'], 500); // jdy2-xb: no internals (update subform line failed)
        }

        return response()->json($result);
    }

    public function destroySubformLine(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'mongo_line_id' => 'required|string|size:24',
        ]);

        try {
            $this->instances->deleteSubformLine(
                $companyId,
                (int) $validated['definition_id'],
                (string) $validated['mongo_instance_id'],
                (string) $validated['mongo_line_id'],
                (int) $request->headers->get('X-System-Id', 0),
                $this->parseAccessFromRequest($request),
                (int) $request->headers->get('X-User-Id', 0)
            );
        } catch (\RuntimeException $e) {
            return $this->mapInstanceException($e);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e); return response()->json(['message' => 'delete subform line failed'], 500); // jdy2-xb: no internals (delete subform line failed)
        }

        return response()->json([
            'message' => 'deleted',
            'mongo_line_id' => $validated['mongo_line_id'],
        ]);
    }

    /**
     * 网关透传的发布数据权限（可选）。未传 X-Form-Access-Enforce=1 时不强制（兼容直连调试）。
     *
     * @return array{data_scope: string|null, created_by_user_ids: list<int>|null, can_create: bool, can_read: bool, can_mutate: bool}|null
     */
    private function parseAccessFromRequest(Request $request): ?array
    {
        if ((string) $request->headers->get('X-Form-Access-Enforce', '') !== '1') {
            return null;
        }

        $rawIds = trim((string) $request->headers->get('X-Form-Created-By-In', ''));
        $createdByUserIds = null;
        if (strtolower($rawIds) === 'null' || $rawIds === '*') {
            $createdByUserIds = null;
        } elseif ($rawIds === '') {
            $createdByUserIds = [];
        } else {
            $createdByUserIds = array_values(array_unique(array_filter(
                array_map(static fn ($v) => (int) trim($v), explode(',', $rawIds)),
                static fn (int $id) => $id > 0
            )));
        }

        return [
            'data_scope' => ($s = trim((string) $request->headers->get('X-Form-Data-Scope', ''))) !== '' ? $s : null,
            'created_by_user_ids' => $createdByUserIds,
            'can_create' => (string) $request->headers->get('X-Form-Can-Create', '0') === '1',
            'can_read' => (string) $request->headers->get('X-Form-Can-Read', '0') === '1',
            'can_mutate' => (string) $request->headers->get('X-Form-Can-Mutate', '0') === '1',
            'is_super_admin' => (string) $request->headers->get('X-Form-Is-Super-Admin', '0') === '1',
        ];
    }

    private function mapInstanceException(\RuntimeException $e): JsonResponse
    {
        if ($e instanceof \App\Jdy2\FieldConflict) { // jdy2-base: field base
            return $e->toResponse();
        }
        if ($e instanceof \App\Jdy2Counter\CounterRejected) { // jdy2-counter
            return $e->toResponse();
        }
        $msg = $e->getMessage();
        if ($msg === 'instance access denied' || $msg === 'instance mutate denied' || $msg === 'instance create denied') {
            return response()->json(['message' => $msg], 403);
        }
        if ($msg === 'instance not found' || $msg === 'subform line not found' || $msg === 'document not found') {
            return response()->json(['message' => $msg], 404);
        }
        if (str_contains($msg, 'exceeds detail limit')) {
            return response()->json(['message' => $msg], 422);
        }
        if ($msg === FormInstanceService::ERR_FLOW_FORM_LOCKED) {
            return response()->json(['message' => $msg], 409);
        }
        if ($msg === FormInstanceService::ERR_INSTANCE_STALE) {
            return response()->json(['message' => $msg, 'code' => 'INSTANCE_STALE'], 409);
        }
        if ($msg === FormInstanceService::ERR_FLOW_FORM_DELETE_DENIED) {
            return response()->json(['message' => $msg], 403);
        }
        // 表单已经写进去了，是下游的审批服务没接住；502 而不是 500，便于和本服务自身的故障区分
        if (str_starts_with($msg, FormInstanceService::ERR_APPROVAL_SYNC_FAILED)) {
            return response()->json(['message' => $msg, 'code' => 'APPROVAL_SYNC_FAILED', 'saved' => true], 502); // jdy2-base: field base
        }
        if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
            return response()->json(['message' => $msg], 503);
        }

        throw $e;
    }
}
