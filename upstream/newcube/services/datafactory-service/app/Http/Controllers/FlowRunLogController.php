<?php

namespace App\Http\Controllers;

use App\Jobs\ExecuteFlowMaterializeJob;
use App\Models\DfFlow;
use App\Support\CompanyScope;
use App\Models\DfFlowRun;
use App\Services\Cache\DataFactoryCacheService;
use App\Services\DataFactory\FlowRunLogService;
use App\Services\DataFactory\FlowRunnerService;
use App\Services\DataFactory\RunCompanyContextException;
use App\Services\DataFactory\RunCompanyContextGuard;
use App\Services\Flow\UnpublishedFlowRunGuard;
use App\Support\DataFactoryCompany;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 数据流运行日志（列表/详情/重跑）与手动执行入口。
 */
class FlowRunLogController extends Controller
{
    public function __construct(
        private readonly RunCompanyContextGuard $runContext,
    ) {}

    public function index(Request $request, int $flowId, FlowRunLogService $logService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:32'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);
        $perPage = (int) ($validated['per_page'] ?? 20);
        $status = isset($validated['status']) ? trim((string) $validated['status']) : null;

        $page = $logService->paginateRuns($appId, $flowId, $companyId, $status, $perPage);
        $items = collect($page->items())->map(fn (DfFlowRun $r) => $logService->serializeRun($r))->values();

        return response()->json([
            'ok' => true,
            'data' => $items,
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $flowId, int $logId, FlowRunLogService $logService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $data = $logService->detail($appId, $flowId, $logId, $companyId);
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '运行记录不存在',
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'data' => $data,
        ]);
    }

    /**
     * 手动触发「更新数据」：事务内锁定数据流并校验并发，创建 pending 记录后投递物化任务，立即返回 run_id 供前端轮询。
     */
    public function run(Request $request, int $flowId, FlowRunnerService $runner)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);
        $operatorId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));

        try {
            $this->runContext->requireOwnedFlow($companyId, $appId, $flowId);
        } catch (RunCompanyContextException $e) {
            $this->runContext->logRejected($e);

            return $this->runContext->json($e);
        }

        $tx = DB::transaction(function () use ($appId, $flowId, $companyId, $operatorId, $runner) {
            $flow = CompanyScope::findFlow($appId, $flowId, $companyId);
            if ($flow) {
                $flow = DfFlow::query()->where('id', $flow->id)->lockForUpdate()->first();
            }
            if (! $flow) {
                return ['code' => 'not_found'];
            }
            if ($runner->hasActiveRunForFlow($appId, $flowId, $companyId) || $runner->isFlowEditLocked($flowId)) {
                return ['code' => 'conflict'];
            }
            if (UnpublishedFlowRunGuard::isBlocked((int) ($flow->publish_status ?? 0), (int) ($flow->has_unpublished_changes ?? 0))) {
                return [
                    'code' => 'unpublished',
                    'publish_version' => (int) ($flow->publish_version ?? 0),
                    'has_unpublished_changes' => (int) ($flow->has_unpublished_changes ?? 0),
                ];
            }

            $run = $runner->createPendingMaterializeRun(
                $appId,
                $flowId,
                'manual',
                'manual',
                $companyId,
                $operatorId > 0 ? $operatorId : null,
                null,
            );

            return ['code' => 'ok', 'run' => $run];
        });

        if (($tx['code'] ?? '') === 'not_found') {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        }
        if (($tx['code'] ?? '') === 'conflict') {
            return response()->json([
                'ok' => false,
                'message' => '当前数据流已有执行中的任务，请稍后再试',
            ], 409);
        }
        if (($tx['code'] ?? '') === 'unpublished') {
            Log::warning(UnpublishedFlowRunGuard::CODE, [
                'flow_id' => $flowId,
                'trigger_source' => 'manual',
                'publish_version' => (int) ($tx['publish_version'] ?? 0),
                'has_unpublished_changes' => (int) ($tx['has_unpublished_changes'] ?? 1),
                'reason' => UnpublishedFlowRunGuard::MESSAGE,
                'at' => now()->toIso8601String(),
            ]);

            return response()->json([
                'ok' => false,
                'code' => UnpublishedFlowRunGuard::CODE,
                'message' => UnpublishedFlowRunGuard::MESSAGE,
            ], 422);
        }

        /** @var \App\Models\DfFlowRun $run */
        $run = $tx['run'];

        try {
            /** 默认走 sync：在响应结束后于当前 PHP 进程执行，无需 jobs 表与 queue:work；生产可设 DATAFACTORY_FLOW_MATERIALIZE_QUEUE_CONNECTION=redis 等并起 worker */
            $materializeQueue = env('DATAFACTORY_FLOW_MATERIALIZE_QUEUE_CONNECTION', 'sync');
            ExecuteFlowMaterializeJob::dispatch((int) $run->id)
                ->onConnection($materializeQueue)
                ->afterResponse();
        } catch (Throwable $e) {
            $runner->markRunSubmissionFailed($run, $e->getMessage());

            return response()->json([
                'ok' => false,
                'message' => '任务投递失败：'.$e->getMessage(),
            ], 500);
        }

        return response()->json([
            'ok' => true,
            'message' => '任务已提交',
            'data' => app(FlowRunLogService::class)->serializeRun($run->fresh()),
        ]);
    }

    /**
     * Lightweight run status polling: reads from Redis first, falls back to MySQL.
     */
    public function status(Request $request, int $flowId, int $logId, DataFactoryCacheService $dfCache)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];

        $cachedStatus = $dfCache->getRunStatus($logId);
        $cachedProgress = $dfCache->getRunProgress($logId);

        if ($cachedStatus !== null) {
            return response()->json([
                'ok' => true,
                'source' => 'cache',
                'data' => [
                    'id' => $logId,
                    'status' => $cachedStatus,
                    'progress' => $cachedProgress,
                ],
            ]);
        }

        $run = DfFlowRun::query()
            ->where('id', $logId)
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->first(['id', 'status', 'output_row_count', 'duration', 'end_time']);

        if (! $run) {
            return response()->json(['ok' => false, 'message' => "\u{672a}\u{627e}\u{5230}"], 404);
        }

        return response()->json([
            'ok' => true,
            'source' => 'db',
            'data' => [
                'id' => (int) $run->id,
                'status' => $run->status,
                'progress' => [
                    'output_row_count' => $run->output_row_count,
                    'duration_ms' => $run->duration,
                ],
            ],
        ]);
    }

    /**
     * 基于历史记录再执行一次（记录 parent_run_id）。
     */
    public function rerun(Request $request, int $flowId, int $logId, FlowRunnerService $runner)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);
        $operatorId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));

        try {
            [$flow, $parent] = $this->runContext->requireRerun($companyId, $appId, $flowId, $logId);
        } catch (RunCompanyContextException $e) {
            $this->runContext->logRejected($e);

            return $this->runContext->json($e);
        }

        // jdy2-xj: rerun while running
        $jdy2Start = \Illuminate\Support\Facades\Cache::lock('df:rerun:'.$flowId, 15);
        if ($runner->hasActiveRunForFlow($appId, $flowId, $companyId) || $runner->isFlowEditLocked($flowId) || ! $jdy2Start->get()) {
            return response()->json([
                'ok' => false,
                'message' => '当前数据流已有执行中的任务，请稍后再试',
            ], 409);
        }
        if (UnpublishedFlowRunGuard::isBlocked((int) ($flow->publish_status ?? 0), (int) ($flow->has_unpublished_changes ?? 0))) {
            $blocked = $runner->recordBlockedRun(
                $appId,
                $flowId,
                'rerun',
                'manual',
                $companyId,
                $operatorId > 0 ? $operatorId : null,
                (int) $parent->id,
                UnpublishedFlowRunGuard::MESSAGE,
            );

            return response()->json([
                'ok' => false,
                'code' => UnpublishedFlowRunGuard::CODE,
                'message' => UnpublishedFlowRunGuard::MESSAGE,
                'data' => app(FlowRunLogService::class)->serializeRun($blocked),
            ], 422);
        }

        try {
            $run = $runner->runMaterialize(
                $appId,
                $flowId,
                'rerun',
                'manual',
                $companyId,
                $operatorId > 0 ? $operatorId : null,
                (int) $parent->id,
            );
        } catch (RunCompanyContextException $e) {
            $this->runContext->logRejected($e);

            return $this->runContext->json($e);
        } finally {
            $jdy2Start->release(); // jdy2-xj: rerun lock release
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{5df2}\u{91cd}\u{65b0}\u{6267}\u{884c}",
            'data' => app(FlowRunLogService::class)->serializeRun($run),
        ]);
    }
}
