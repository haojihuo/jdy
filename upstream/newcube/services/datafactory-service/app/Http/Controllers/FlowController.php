<?php

namespace App\Http\Controllers;

use App\Models\DfFlow;
use App\Models\DfFlowNode;
use App\Services\Cache\DataFactoryCacheService;
use App\Support\CompanyScope;
use App\Support\DataFactoryCompany;
use App\Services\Flow\FlowCanvasLoadService;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowOutputDataService;
use App\Services\Flow\FlowOutputDataUnavailableException;
use App\Services\Flow\FlowCopyService;
use App\Services\DataFactory\Cron\CronServerSyncException;
use App\Services\Flow\FlowDeleteService;
use App\Services\Flow\FlowPublishService;
use App\Services\Plan\DataFactoryCardQuotaExceededException;
use App\Services\Plan\DataFactoryCardQuotaService;
use App\Services\Plan\PlanQuotaUnavailableException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FlowController extends Controller
{
    /**
     * 套餐数据工厂卡片用量（列表「新建」预检）。
     */
    public function quota(Request $request, DataFactoryCardQuotaService $cardQuotas)
    {
        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $data = $cardQuotas->usage($companyId);
        } catch (PlanQuotaUnavailableException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 503);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{6570}\u{636e}\u{6d41}\u{914d}\u{989d}",
            'data' => [
                'used' => $data['used'],
                'limit' => $data['unlimited'] ? null : $data['limit'],
                'can_create' => $data['can_create'],
                'unlimited' => $data['unlimited'],
                'message' => $data['message'],
            ],
        ]);
    }

    /**
     * 编排编辑：拉取单条数据流画布（节点、连线、配置回显）。
     */
    public function show(Request $request, int $flowId, FlowCanvasLoadService $flowCanvasLoadService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);

        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $data = $flowCanvasLoadService->loadForEdit((int) $validated['app_id'], $flowId, $companyId);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{6570}\u{636e}\u{6d41}\u{8be6}\u{60c5}",
            'data' => $data,
        ]);
    }

    /**
     * Paginated rows from the flow's materialized result table.
     */
    public function outputData(Request $request, int $flowId, FlowOutputDataService $outputData)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $companyId = DataFactoryCompany::idOrFail($request);
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 20);

        try {
            $data = $outputData->page((int) $validated['app_id'], $flowId, $companyId, $page, $perPage);
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        } catch (FlowOutputDataUnavailableException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{6570}\u{636e}\u{6d41}\u{8f93}\u{51fa}",
            'data' => $data,
        ]);
    }

    /**
     * 数据流列表接口（用于前端列表页）。
     * 按创建时间倒序；「更新数据」只刷新 display_update_time，不改变卡片顺序。
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'status' => ['nullable', 'integer', 'in:0,1'],
            'keyword' => ['nullable', 'string', 'max:128'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idOrFail($request);
        $status = $validated['status'] ?? null;
        $keyword = trim((string) ($validated['keyword'] ?? ''));
        $perPage = (int) ($validated['per_page'] ?? 20);

        // 结果表：按 flow_id 聚合一个展示记录
        $resultTableSub = DB::table('df_result_tables')
            ->select(
                'flow_id',
                DB::raw('MAX(table_name) as table_name'),
                DB::raw('MAX(dataset_name) as dataset_name'),
                DB::raw('MAX(last_update_time) as last_update_time')
            )
            ->where('status', 1)
            ->where('company_id', $companyId)
            ->groupBy('flow_id');

        // 输出节点配置：作为结果表缺失时的补充
        $outputConfigSub = DB::table('df_node_output_config')
            ->select(
                'flow_id',
                DB::raw('MAX(target_table_name) as target_table_name'),
                DB::raw('MAX(dataset_name) as dataset_name')
            )
            ->groupBy('flow_id');

        // 最近一次「成功」物化/运行的结束时间（用于列表「最后更新」优先展示）
        $lastSuccessRunSub = DB::table('df_flow_runs')
            ->select(
                'flow_id',
                DB::raw('MAX(end_time) as last_success_end')
            )
            ->where('app_id', $appId)
            ->where('company_id', $companyId)
            ->where('status', 'success')
            ->whereNotNull('end_time')
            ->groupBy('flow_id');

        $query = DfFlow::query()
            ->from('df_flows as f')
            ->leftJoinSub($resultTableSub, 'rt', function ($join) {
                $join->on('rt.flow_id', '=', 'f.id');
            })
            ->leftJoinSub($outputConfigSub, 'oc', function ($join) {
                $join->on('oc.flow_id', '=', 'f.id');
            })
            ->leftJoinSub($lastSuccessRunSub, 'lsr', function ($join) {
                $join->on('lsr.flow_id', '=', 'f.id');
            })
            ->where('f.app_id', $appId)
            ->where('f.company_id', $companyId)
            ->select([
                'f.id',
                'f.app_id',
                'f.flow_code',
                'f.flow_name',
                'f.status',
                'f.publish_status',
                'f.publish_version',
                'f.published_at',
                'f.last_run_time',
                'f.last_run_status',
                'f.updated_at',
                DB::raw('COALESCE(rt.table_name, oc.target_table_name) as output_table_name'),
                DB::raw('COALESCE(rt.dataset_name, oc.dataset_name) as output_dataset_name'),
                DB::raw('COALESCE(lsr.last_success_end, rt.last_update_time, f.last_run_time, f.updated_at) as display_update_time'),
            ]);

        if ($status !== null && $status !== '') {
            $query->where('f.status', (int) $status);
        }

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('f.flow_name', 'like', "%{$keyword}%")
                    ->orWhere('f.flow_code', 'like', "%{$keyword}%");
            });
        }

        $paginator = $query
            ->orderByDesc('f.created_at')
            ->orderByDesc('f.id')
            ->paginate($perPage)
            ->appends($request->query());

        $items = collect($paginator->items())->map(function ($row) {
            $publishedAt = $row->published_at;
            if ($publishedAt instanceof \DateTimeInterface) {
                $publishedAt = $publishedAt->format(\DateTimeInterface::ATOM);
            } elseif ($publishedAt !== null && $publishedAt !== '') {
                $publishedAt = (string) $publishedAt;
            } else {
                $publishedAt = null;
            }

            return [
                'id' => (int) $row->id,
                'app_id' => (int) $row->app_id,
                'flow_code' => $row->flow_code,
                'flow_name' => $row->flow_name,
                'status' => (int) $row->status,
                'publish_status' => (int) ($row->publish_status ?? 0),
                'publish_version' => (int) ($row->publish_version ?? 0),
                'published_at' => $publishedAt,
                'last_run_time' => $row->last_run_time,
                'last_run_status' => $row->last_run_status,
                'updated_at' => $row->updated_at,
                'output_table_name' => $row->output_table_name,
                'output_dataset_name' => $row->output_dataset_name,
                'display_update_time' => $row->display_update_time,
            ];
        })->values();

        return response()->json([
            'ok' => true,
            'message' => "\u{6570}\u{636e}\u{6d41}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * 保存画布：整流替换 df_flow_nodes / df_flow_edges 及 input/join/output 节点配置表。
     */
    public function save(Request $request, FlowCanvasSaveService $flowCanvasSaveService, DataFactoryCacheService $dfCache)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'flow_id' => ['nullable', 'integer', 'min:1'],
            'flow_code' => ['nullable', 'string', 'max:64'],
            'flow_name' => ['required', 'string', 'max:128'],
            'canvas_json' => ['nullable', 'array'],
            'nodes' => ['required', 'array', 'min:1'],
            'nodes.*.client_id' => ['required', 'string', 'max:128'],
            'nodes.*.type' => ['required', 'string', 'max:32', Rule::in(DfFlowNode::ALLOWED_NODE_TYPES)],
            'nodes.*.name' => ['required', 'string', 'max:128'],
            'nodes.*.pos_x' => ['nullable', 'numeric'],
            'nodes.*.pos_y' => ['nullable', 'numeric'],
            'nodes.*.config' => ['nullable', 'array'],
            'edges' => ['required', 'array'],
            'edges.*.from_client_id' => ['required', 'string', 'max:128'],
            'edges.*.to_client_id' => ['required', 'string', 'max:128'],
            'edges.*.client_id' => ['nullable', 'string', 'max:128'],
        ], [
            'nodes.*.type.in' => '节点类型不受支持：:input',
        ]);

        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $data = $flowCanvasSaveService->save($validated, $companyId);
        } catch (DataFactoryCardQuotaExceededException $e) {
            return response()->json([
                'ok' => false,
                'code' => 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED',
                'message' => $e->getMessage(),
                'used' => $e->used,
                'limit' => $e->limit,
            ], 409);
        } catch (PlanQuotaUnavailableException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 503);
        }

        $userId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        if ($userId > 0 && isset($data['flow_id'])) {
            $dfCache->forgetDraft((int) $data['flow_id'], $userId);
        }

        $data['formula_reference_errors'] = [];
        if (isset($data['flow_id'])) {
            try {
                $data['formula_reference_errors'] = app(\App\Services\Flow\FlowGraphPublishValidator::class)
                    ->collectFormulaReferenceErrors((int) $validated['app_id'], (int) $data['flow_id'], $companyId);
            } catch (\Throwable) {
                $data['formula_reference_errors'] = [];
            }
        }

        return response()->json([
            'ok' => true,
            'message' => '保存成功',
            'data' => $data,
        ]);
    }

    /**
     * 仅更新数据流标题（df_flows.flow_name），用于编排页失焦保存。
     */
    public function updateTitle(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'flow_id' => ['required', 'integer', 'min:1'],
            'flow_name' => ['required', 'string', 'max:128'],
        ]);

        $appId = (int) $validated['app_id'];
        $flowId = (int) $validated['flow_id'];
        $name = trim((string) $validated['flow_name']);
        if ($name === '') {
            $name = '未命名数据准备';
        } else {
            $name = Str::limit($name, 128, '');
        }

        $companyId = DataFactoryCompany::idOrFail($request);
        $flow = CompanyScope::findFlow($appId, $flowId, $companyId);

        if (! $flow) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        }

        $flow->flow_name = $name;
        $flow->save();

        return response()->json([
            'ok' => true,
            'message' => "\u{6807}\u{9898}\u{5df2}\u{66f4}\u{65b0}",
            'data' => [
                'flow_id' => (int) $flow->id,
                'flow_name' => $flow->flow_name,
            ],
        ]);
    }

    /**
     * 复制数据流：可选自定义标题；否则名称追加「_副本」。新编码、新节点/连线 ID，发布与运行信息重置。
     */
    public function copy(Request $request, int $flowId, FlowCopyService $flowCopyService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'flow_name' => ['nullable', 'string', 'max:128'],
        ]);

        $appId = (int) $validated['app_id'];
        $userId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        $flowNameRaw = $validated['flow_name'] ?? null;
        $flowName = is_string($flowNameRaw) && trim($flowNameRaw) !== '' ? trim($flowNameRaw) : null;

        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $flow = $flowCopyService->copy($appId, $flowId, $userId, $flowName, $request->ip(), $companyId);
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        } catch (DataFactoryCardQuotaExceededException $e) {
            return response()->json([
                'ok' => false,
                'code' => 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED',
                'message' => $e->getMessage(),
                'used' => $e->used,
                'limit' => $e->limit,
            ], 409);
        } catch (PlanQuotaUnavailableException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 503);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => '复制未通过校验',
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => '复制成功',
            'data' => [
                'flow_id' => (int) $flow->id,
                'flow_code' => (string) $flow->flow_code,
                'flow_name' => (string) $flow->flow_name,
            ],
        ]);
    }

    /**
     * 删除数据流：事务删除元数据、写审计日志；提交后按参数 DROP 物理结果表。
     */
    public function destroy(Request $request, int $flowId, FlowDeleteService $flowDeleteService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'drop_physical_tables' => ['nullable', 'boolean'],
        ]);

        $appId = (int) $validated['app_id'];
        $dropPhysical = array_key_exists('drop_physical_tables', $validated)
            ? (bool) $validated['drop_physical_tables']
            : true;
        $operatorId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        $operatorId = $operatorId > 0 ? $operatorId : null;

        $companyId = DataFactoryCompany::idOrFail($request);
        $authorization = trim((string) $request->header('Authorization', ''));

        try {
            $data = $flowDeleteService->delete(
                $appId,
                $flowId,
                $companyId,
                $operatorId,
                $dropPhysical,
                $request->ip(),
                $authorization,
            );
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        } catch (CronServerSyncException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 502);
        } catch (ValidationException $e) {
            $first = collect($e->errors())->flatten()->first();

            return response()->json([
                'ok' => false,
                'message' => is_string($first) && $first !== '' ? $first : $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'code' => 0,
            'message' => '删除成功',
            'data' => $data,
        ]);
    }

    /**
     * 发布数据流：服务端校验已落库画布 → 物化输出表样例 → 写入发布版本与 publish_status。
     */
    public function publish(Request $request, int $flowId, FlowPublishService $flowPublishService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);

        $appId = (int) $validated['app_id'];
        $operatorId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        $operatorId = $operatorId > 0 ? $operatorId : null;

        $companyId = DataFactoryCompany::idOrFail($request);

        try {
            $data = $flowPublishService->publish($appId, $flowId, $companyId, $operatorId, $request->ip());
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => '发布校验未通过',
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => '发布成功',
            'data' => $data,
        ]);
    }

    /**
     * Auto-save canvas draft to Redis (frontend debounced, ~5s interval).
     */
    public function saveDraft(Request $request, int $flowId, DataFactoryCacheService $dfCache)
    {
        $validated = $request->validate([
            'canvas_data' => ['required', 'array'],
        ]);

        $userId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        if ($userId <= 0) {
            return response()->json(['ok' => false, 'message' => "\u{7f3a}\u{5c11}\u{7528}\u{6237} ID"], 422);
        }

        $dfCache->saveDraft($flowId, $userId, $validated['canvas_data']);

        return response()->json(['ok' => true, 'message' => "\u{8349}\u{7a3f}\u{5df2}\u{4fdd}\u{5b58}"]);
    }

    /**
     * Retrieve canvas draft from Redis (called when opening flow editor).
     */
    public function getDraft(Request $request, int $flowId, DataFactoryCacheService $dfCache)
    {
        $userId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        if ($userId <= 0) {
            return response()->json(['ok' => true, 'data' => null]);
        }

        $draft = $dfCache->getDraft($flowId, $userId);

        return response()->json([
            'ok' => true,
            'data' => $draft,
            'has_draft' => $draft !== null,
        ]);
    }

    /**
     * Discard canvas draft (e.g. after user saves or dismisses recovery prompt).
     */
    public function discardDraft(Request $request, int $flowId, DataFactoryCacheService $dfCache)
    {
        $userId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        if ($userId > 0) {
            $dfCache->forgetDraft($flowId, $userId);
        }

        return response()->json(['ok' => true, 'message' => "\u{8349}\u{7a3f}\u{5df2}\u{4e22}\u{5f03}"]);
    }
}
