<?php

namespace App\Http\Controllers;

use App\Market\MarketDataFactoryOps;
use App\Models\DfFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * jdy2-market: MG —— 数据工厂的应用市场内部口（overlay 新增文件，路由在 MarketDataFactoryServiceProvider 里注册）。
 * 只给 installer-service 在本机直连调用，鉴权见 MarketInternalToken；企业只取 X-Company-Id 可信头。返回统一 {code, message, data}。
 *
 *   POST /api/v1/internal/market/datafactory/data-sources/delete   {source_ids:[int]} 和 / 或 {app_id, source_codes:[cube_<sys>_<col>]}
 *        200 {deleted:[id], already_deleted:[id], missing:[id], missing_codes:[code]}
 *        409 STATE_CONFLICT {references:[{source_id, flow_id, flow_name, app_id}]}  还有流在用，整批一个都不删
 *   POST /api/v1/internal/market/datafactory/flows/suspend        {app_id?, flow_ids?:[int]}（至少给一个；都给 = 这个应用里的这些流）
 *        200 {suspended:[{id, flow_id, app_id, prev_state}], skipped:[{flow_id, state}], missing:[id]}
 *   POST /api/v1/internal/market/datafactory/flows/resume         {items:[{flow_id 或 id, prev_state?}]} 或 {flow_ids:[int]}
 *        200 {resumed:[{id, flow_id, app_id, state}], skipped:[{flow_id, reason}]}
 *   GET  /api/v1/internal/market/datafactory/apps/{appId}/objects   或   GET .../objects?app_ids=4,99（两种 app_id 约定一次扫）
 *        200 {flows:[{id, app_id, flow_code, flow_name, status, schedule_enabled, market_suspended}],
 *             data_sources:[{id, app_id, source_code, source_name, dataset_name, menu_name, system_id, column_id, source_type, status,
 *                            fields:[{field_code, field_name, field_type}]}]}
 *   GET  /api/v1/internal/market/datafactory/flows/{flowId}/output
 *        200 {flow_id, app_id, fields:[{fieldId, fieldName, fieldType}], table, materialized}   404 NOT_FOUND
 *   POST /api/v1/internal/market/datafactory/flows/delete        {app_id, flow_ids:[int], drop_physical_tables?}
 *        200 {deleted:[id], missing:[id]}
 */
class MarketDataFactoryController extends Controller
{
    public function __construct(private readonly MarketDataFactoryOps $ops) {}

    public function deleteSources(Request $request): JsonResponse
    {
        // 两种给法（可以同时给）：source_ids（安装时记下的 id）；或 app_id + source_codes（kit 的 deleteDataset(systemId, sourceCode)）
        $v = Validator::make($request->all(), [
            'source_ids' => ['nullable', 'array', 'max:'.MarketDataFactoryOps::MAX_IDS, 'required_without:source_codes'],
            'source_ids.*' => ['required', 'integer', 'min:1'],
            'source_codes' => ['nullable', 'array', 'max:'.MarketDataFactoryOps::MAX_IDS, 'required_without:source_ids'],
            'source_codes.*' => ['required', 'string', 'max:64'],
            'app_id' => ['nullable', 'integer', 'min:1', 'required_with:source_codes'],
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }
        $ids = array_map('intval', (array) $request->input('source_ids', []));
        $missingCodes = [];
        if ($request->filled('source_codes')) {
            [$byCode, $missingCodes] = $this->ops->sourceIdsByCode($this->company($request), (int) $request->input('app_id'), (array) $request->input('source_codes'));
            $ids = array_merge($ids, $byCode);
        }
        $r = $ids === []
            ? ['ok' => true, 'deleted' => [], 'already_deleted' => [], 'missing' => []]
            : $this->ops->deleteSources($this->company($request), $this->user($request), $ids);
        if (! $r['ok']) {
            return $this->out('STATE_CONFLICT', 'data source is still referenced by flows', ['references' => $r['references']], 409);
        }
        unset($r['ok']);

        return $this->out('OK', 'ok', $r + ['missing_codes' => $missingCodes]);
    }

    public function suspend(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'app_id' => ['nullable', 'integer', 'min:1', 'required_without:flow_ids'],
            'flow_ids' => ['nullable', 'array', 'min:1', 'max:'.MarketDataFactoryOps::MAX_IDS, 'required_without:app_id'],
            'flow_ids.*' => ['integer', 'min:1'],
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }
        $appId = $request->input('app_id');
        $flowIds = $request->input('flow_ids');

        return $this->out('OK', 'ok', $this->ops->suspendFlows(
            $this->company($request),
            $this->user($request),
            $appId === null ? null : (int) $appId,
            is_array($flowIds) ? $flowIds : null,
        ));
    }

    public function resume(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'items' => ['nullable', 'array', 'max:'.MarketDataFactoryOps::MAX_IDS, 'required_without:flow_ids'],
            'items.*.flow_id' => ['nullable', 'integer', 'min:1', 'required_without:items.*.id'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.prev_state' => ['nullable', 'string', 'in:enabled,disabled'],
            'flow_ids' => ['nullable', 'array', 'max:'.MarketDataFactoryOps::MAX_IDS, 'required_without:items'],
            'flow_ids.*' => ['integer', 'min:1'],
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }
        // 还原到哪个状态以服务端登记为准（df_market_suspensions）；items 里的 prev_state 只做核对之用，不采信
        $ids = [];
        foreach ((array) $request->input('items', []) as $it) {
            $ids[] = (int) ($it['flow_id'] ?? $it['id'] ?? 0);
        }
        foreach ((array) $request->input('flow_ids', []) as $id) {
            $ids[] = (int) $id;
        }

        return $this->out('OK', 'ok', $this->ops->resumeFlows($this->company($request), $this->user($request), array_values(array_filter($ids))));
    }

    public function objects(Request $request, string $appId): JsonResponse
    {
        if (! ctype_digit($appId) || (int) $appId <= 0) {
            return $this->invalid(['app_id' => ['positive integer']]);
        }

        return $this->out('OK', 'ok', $this->ops->listApps($this->company($request), [(int) $appId]));
    }

    /** GET /objects?app_ids=4,99（或 app_ids[]=4&app_ids[]=99）：两种 app_id 约定一次扫完 */
    public function objectsMulti(Request $request): JsonResponse
    {
        $raw = $request->query('app_ids', '');
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($list as $x) {
            $x = trim((string) $x);
            if ($x === '') {
                continue;
            }
            if (! ctype_digit($x) || (int) $x <= 0) {
                return $this->invalid(['app_ids' => ['positive integers']]);
            }
            $ids[] = (int) $x;
        }
        if ($ids === [] || count($ids) > 20) {
            return $this->invalid(['app_ids' => ['1 to 20 app ids']]);
        }

        return $this->out('OK', 'ok', $this->ops->listApps($this->company($request), $ids));
    }

    /** GET /flows/{flowId}/output → {flow_id, app_id, fields:[{fieldId, fieldName, fieldType}], table, materialized}；不是本企业的流 404 */
    public function flowOutput(Request $request, string $flowId): JsonResponse
    {
        if (! ctype_digit($flowId) || (int) $flowId <= 0) {
            return $this->invalid(['flow_id' => ['positive integer']]);
        }
        $r = $this->ops->flowOutput($this->company($request), (int) $flowId);

        return $r === null ? $this->out('NOT_FOUND', 'flow not found', null, 404) : $this->out('OK', 'ok', $r);
    }

    /** GET /usage → {used}：企业现有几条数据流（安装前用量自检），与 DataFactoryQuota 同口径 */
    public function usage(Request $request): JsonResponse
    {
        return $this->out('OK', 'ok', ['used' => (int) DfFlow::query()->where('company_id', $this->company($request))->count(),
            'external_sources' => \App\Jdy2Billing\ExternalSource::planValue($this->company($request))]);
    }

    /** POST /flows/delete {app_id, flow_ids:[int], drop_physical_tables?: bool = true} → {deleted, missing} */
    public function deleteFlows(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'app_id' => ['required', 'integer', 'min:1'],
            'flow_ids' => ['required', 'array', 'min:1', 'max:'.MarketDataFactoryOps::MAX_IDS],
            'flow_ids.*' => ['integer', 'min:1'],
            'drop_physical_tables' => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }

        return $this->out('OK', 'ok', $this->ops->deleteFlows(
            $this->company($request), $this->user($request), (int) $request->input('app_id'),
            (array) $request->input('flow_ids'), (bool) $request->input('drop_physical_tables', true),
        ));
    }

    private function company(Request $request): int
    {
        return (int) $request->attributes->get('market_company_id');
    }

    private function user(Request $request): int
    {
        return (int) $request->attributes->get('market_user_id', 0);
    }

    private function invalid(array $errors): JsonResponse
    {
        return $this->out('VALIDATION_FAILED', 'validation failed', ['errors' => $errors], 422);
    }

    private function out(string $code, string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
