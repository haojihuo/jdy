<?php

namespace App\Services\DataFactory;

use App\Jobs\ExecuteFlowMaterializeJob;
use App\Models\DfFlow;
use App\Models\DfFlowRun;
use App\Models\DfNodeOutputConfig;
use App\Services\Cache\DataFactoryCacheService;
use App\Services\Flow\FlowOutputMaterializeService;
use App\Services\Flow\UnpublishedFlowRunGuard;
use App\Services\Mongo\FlowRunDetailMongoRepository;
use App\Services\Tenant\TenantDataPlane;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 执行数据流（输出物化 / 刷新结果表），并维护 df_flow_runs、df_flows.last_run_*。
 *
 * - 「更新数据」：先落 pending 记录并投递 {@see ExecuteFlowMaterializeJob}（afterResponse），再异步物化。
 * - 调度 / 重跑：仍走同步 {@see runMaterialize}（当场执行完毕）。
 */
class FlowRunnerService
{
    public function __construct(
        private readonly FlowOutputMaterializeService $materialize,
        private readonly TenantDataPlane $dataPlane,
        private readonly DataFactoryCacheService $dfCache,
        private readonly FlowRunDetailMongoRepository $runDetailMongo,
        private readonly RunCompanyContextGuard $runContext,
    ) {}

    /**
     * 同一应用 + 数据流 + 企业维度下，是否存在尚未结束的异步/同步执行（pending / running）。
     */
    public function hasActiveRunForFlow(int $appId, int $flowId, ?int $companyId): bool
    {
        \App\Support\Jdy2FlowRunHealer::failStaleRuns($appId, $flowId); // jdy2-audit: Z-084 heal stale runs

        if ($this->dfCache->getFlowRunLockHolder($flowId) !== null) {
            return true;
        }

        $q = DfFlowRun::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->whereIn('status', ['pending', 'running']);
        if ($companyId !== null) {
            $q->where(function ($w) use ($companyId) {
                $w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company
            });
        }

        return $q->exists();
    }

    /**
     * 创建 pending 运行记录并投递物化任务（响应返回后再执行，见 Job::dispatch()->afterResponse）。
     */
    public function createPendingMaterializeRun(
        int $appId,
        int $flowId,
        string $triggerSource,
        string $runType,
        ?int $companyId,
        ?int $operatorUserId,
        ?int $parentRunId = null,
    ): DfFlowRun {
        $run = $this->newRunRecord(
            $appId,
            $flowId,
            $triggerSource,
            $runType,
            $companyId,
            $operatorUserId,
            $parentRunId,
            'pending',
        );

        $this->dfCache->setRunStatus((int) $run->id, 'pending');

        return $run;
    }

    public function isFlowEditLocked(int $flowId): bool
    {
        return $this->dfCache->isFlowEditLocked($flowId);
    }

    /**
     * Record a terminal failure without materializing. Status is failed, never success.
     */
    public function recordBlockedRun(
        int $appId,
        int $flowId,
        string $triggerSource,
        string $runType,
        ?int $companyId,
        ?int $operatorUserId,
        ?int $parentRunId,
        string $message,
    ): DfFlowRun {
        $flow = DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->first();
        Log::warning(UnpublishedFlowRunGuard::CODE, [
            'flow_id' => $flowId,
            'trigger_source' => $triggerSource,
            'publish_version' => (int) ($flow->publish_version ?? 0),
            'has_unpublished_changes' => (int) ($flow->has_unpublished_changes ?? 0),
            'reason' => $message,
            'at' => now()->toIso8601String(),
        ]);

        $run = $this->newRunRecord(
            $appId,
            $flowId,
            $triggerSource,
            $runType,
            $companyId,
            $operatorUserId,
            $parentRunId,
            'failed',
        );
        $run->end_time = now();
        $run->duration = 0;
        $run->error_message = Str::limit($message, 65000, '');
        $run->save();

        try {
            $this->runDetailMongo->upsert((int) $run->id, [
                'sql_snapshot' => null,
                'output_summary' => null,
                'input_summary' => null,
                'error_message' => Str::limit($message, 65000, ''),
                'error_stack' => null,
            ]);
        } catch (Throwable) {
            // MySQL error_message already stores the block reason.
        }

        $this->dfCache->setRunStatus((int) $run->id, 'failed', [
            'error' => Str::limit($message, 200, ''),
        ]);

        DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->update([
            'last_run_time' => $run->end_time,
            'last_run_status' => 'failed',
        ]);

        return $run;
    }

    /**
     * 投递失败时：将刚创建的 pending 记录标记为 failed，避免列表永远停在排队中。
     */
    public function markRunSubmissionFailed(DfFlowRun $run, string $message): void
    {
        $run->status = 'failed';
        $run->end_time = now();
        $run->duration = 0;
        $run->error_message = Str::limit($message, 65000, '');
        $run->save();

        $this->dfCache->setRunStatus((int) $run->id, 'failed');
        $this->dfCache->releaseFlowRunLock((int) $run->flow_id);
    }

    /**
     * 队列 worker 执行入口：将 pending 置为 running 后执行物化（行级锁避免双消费）。
     */
    public function processQueuedRun(int $runId): void
    {
        $run = DfFlowRun::query()->find($runId);
        if (! $run) {
            return;
        }

        $flowId = (int) $run->flow_id;

        if (! $this->dfCache->acquireFlowRunLock($flowId, $runId)) {
            return;
        }

        DB::transaction(function () use ($runId): void {
            $run = DfFlowRun::query()->where('id', $runId)->lockForUpdate()->first();
            if (! $run) {
                return;
            }
            if ($run->status === 'success' || $run->status === 'failed' || $run->status === 'cancelled') {
                return;
            }
            if ($run->status === 'running') {
                return;
            }
            if ($run->status === 'pending') {
                $run->status = 'running';
                $run->start_time = $run->start_time ?? now();
                $run->save();
            }
        });

        $run = DfFlowRun::query()->find($runId);
        if (! $run || $run->status !== 'running') {
            $this->dfCache->releaseFlowRunLock($flowId);

            return;
        }

        $this->dfCache->setRunStatus($runId, 'running');

        try {
            $this->finalizeMaterializeOnRun($run);
            $run->refresh();
        } finally {
            $this->dfCache->releaseFlowRunLock($flowId);
        }
    }

    /**
     * Job 在队列层失败（序列化/中间件等）时的兜底。
     */
    public function markQueuedRunFailedIfStillActive(int $runId, ?Throwable $e): void
    {
        $run = DfFlowRun::query()->find($runId);
        if (! $run || ! in_array($run->status, ['pending', 'running'], true)) {
            return;
        }
        $run->status = 'failed';
        $run->end_time = now();
        $run->duration = $run->start_time !== null
            ? (int) max(0, round((microtime(true) - $run->start_time->getTimestamp()) * 1000))
            : 0;
        $run->error_message = Str::limit($e !== null ? $e->getMessage() : '队列执行异常', 65000, '');
        if ($e !== null) {
            $run->error_stack = Str::limit($e->getTraceAsString(), 65000, '');
        }
        $run->save();

        $this->dfCache->setRunStatus($runId, 'failed');
        $this->dfCache->releaseFlowRunLock((int) $run->flow_id);

        DfFlow::query()->where('id', $run->flow_id)->where('app_id', $run->app_id)->update([
            'last_run_time' => $run->end_time,
            'last_run_status' => 'failed',
        ]);
    }

    /**
     * @param  string  $triggerSource  manual | schedule | rerun（写入 df_flow_runs.trigger_source）
     * @param  string  $runType       manual | scheduled（写入 df_flow_runs.run_type）
     */
    public function runMaterialize(
        int $appId,
        int $flowId,
        string $triggerSource,
        string $runType,
        ?int $companyId,
        ?int $operatorUserId,
        ?int $parentRunId = null,
    ): DfFlowRun {
        $flow = $this->runContext->assertMaterializeAllowed($companyId, $appId, $flowId);
        if (UnpublishedFlowRunGuard::isBlocked((int) ($flow->publish_status ?? 0), (int) ($flow->has_unpublished_changes ?? 0))) {
            return $this->recordBlockedRun(
                $appId,
                $flowId,
                $triggerSource,
                $runType,
                $companyId,
                $operatorUserId,
                $parentRunId,
                UnpublishedFlowRunGuard::MESSAGE,
            );
        }

        $run = $this->newRunRecord(
            $appId,
            $flowId,
            $triggerSource,
            $runType,
            $companyId,
            $operatorUserId,
            $parentRunId,
            'running',
        );

        $this->dfCache->acquireFlowRunLock($flowId, (int) $run->id);
        $this->dfCache->setRunStatus((int) $run->id, 'running');

        try {
            $this->finalizeMaterializeOnRun($run);
            $run->refresh();
        } finally {
            $this->dfCache->releaseFlowRunLock($flowId);
        }

        return $run;
    }

    private function newRunRecord(
        int $appId,
        int $flowId,
        string $triggerSource,
        string $runType,
        ?int $companyId,
        ?int $operatorUserId,
        ?int $parentRunId,
        string $initialStatus,
    ): DfFlowRun {
        $runNo = 'run_'.Str::lower(Str::random(24));
        \App\Jdy2Billing\DataFactoryQuota::consumeRun($companyId, $flowId, $runNo, $initialStatus, $operatorUserId); // jdy2-billing: df_runs

        $run = new DfFlowRun;
        $run->tenant_id = null;
        $run->company_id = $companyId;
        $run->app_id = $appId;
        $run->flow_id = $flowId;
        $run->parent_run_id = $parentRunId;
        $run->run_no = Str::limit($runNo, 64, '');
        $run->run_type = Str::limit($runType, 16, '');
        $run->trigger_source = Str::limit($triggerSource, 32, '');
        $run->status = Str::limit($initialStatus, 16, '');
        $run->start_time = now();
        $run->end_time = null;
        $run->duration = null;
        $run->input_summary_json = null;
        $run->output_summary_json = null;
        $run->error_message = null;
        $run->sql_snapshot = null;
        $run->error_stack = null;
        $run->input_row_count = null;
        $run->output_row_count = null;
        $run->affected_row_count = null;
        $run->output_table_name = null;
        $run->result_table_id = null;
        $run->created_by = $operatorUserId;
        $run->updated_by = $operatorUserId;
        $run->save();

        return $run;
    }

    /**
     * 对已有运行记录执行物化并写回 success/failed（与调度/重跑共用核心逻辑）。
     */
    private function finalizeMaterializeOnRun(DfFlowRun $run): void
    {
        $appId = (int) $run->app_id;
        $flowId = (int) $run->flow_id;
        $companyId = $run->company_id !== null ? (int) $run->company_id : null;
        $outTable = '';

        $started = microtime(true);
        try {
            if ($companyId === null || $companyId < 1) {
                try {
                    $this->dataPlane->configureForCompany(null);
                } catch (Throwable) {
                    // Invalid company clears tenant_mysql before the exception.
                }
                throw new RunCompanyContextException(RunCompanyContextGuard::MISSING_COMPANY_ID, (int) $companyId, $flowId, $appId, (int) $run->id);
            }
            $this->dataPlane->configureForCompany($companyId);
            $flowRow = $this->runContext->assertMaterializeAllowed($companyId, $appId, $flowId);
            $outTable = (string) (DfNodeOutputConfig::query()
                ->where('app_id', $appId)
                ->where('flow_id', $flowId)
                ->value('target_table_name') ?? '');
            if (UnpublishedFlowRunGuard::isBlocked((int) ($flowRow->publish_status ?? 0), (int) ($flowRow->has_unpublished_changes ?? 0))) {
                Log::warning(UnpublishedFlowRunGuard::CODE, [
                    'flow_id' => $flowId,
                    'trigger_source' => (string) $run->trigger_source,
                    'publish_version' => (int) ($flowRow->publish_version ?? 0),
                    'has_unpublished_changes' => (int) ($flowRow->has_unpublished_changes ?? 0),
                    'reason' => UnpublishedFlowRunGuard::MESSAGE,
                    'at' => now()->toIso8601String(),
                ]);
                throw new \RuntimeException(UnpublishedFlowRunGuard::MESSAGE);
            }

            \App\Support\Jdy2FlowRunHealer::begin($run); // jdy2-audit: Z-084 heartbeat begin
            $mat = $this->materialize->materialize($appId, $flowId, $companyId);
            \App\Support\Jdy2FlowRunHealer::end(); // jdy2-audit: Z-084 heartbeat end
            $inserted = (int) ($mat['inserted'] ?? 0);
            $table = (string) ($mat['table'] ?? '');

            $durationMs = (int) round((microtime(true) - $started) * 1000);

            $run->status = 'success';
            $run->end_time = now();
            $run->duration = $durationMs;
            $run->output_table_name = $table !== '' ? Str::limit($table, 128, '') : ($outTable !== '' ? Str::limit($outTable, 128, '') : null);
            $run->output_row_count = $inserted;
            $run->affected_row_count = $inserted;
            $sqlSnapshot = $table !== ''
                ? Str::limit('INSERT INTO `'.$table.'` (materialize)', 60000, '')
                : null;
            $outputSummary = ['materialize' => $mat];

            $run->output_row_count = $inserted;
            $run->affected_row_count = $inserted;
            $run->save();

            $this->runDetailMongo->upsert((int) $run->id, [
                'sql_snapshot' => $sqlSnapshot,
                'output_summary' => $outputSummary,
                'input_summary' => null,
                'error_message' => null,
                'error_stack' => null,
            ]);

            $this->dfCache->setRunStatus((int) $run->id, 'success', [
                'output_row_count' => $inserted,
                'duration_ms' => $durationMs,
            ]);

            DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->update([
                'last_run_time' => $run->end_time,
                'last_run_status' => 'success',
            ]);
        } catch (Throwable $e) {
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $run->status = 'failed';
            $run->end_time = now();
            $run->duration = $durationMs;
            $run->output_table_name = $outTable !== '' ? Str::limit($outTable, 128, '') : null;
            if ($e instanceof RunCompanyContextException) {
                $this->runContext->logRejected($e);
                try {
                    $this->dataPlane->configureForCompany(null);
                } catch (Throwable) {
                    // Drop the tenant connection after a rejected run.
                }
                $run->error_message = Str::limit($e->getMessage(), 65000, '');
            } elseif ($e->getMessage() === UnpublishedFlowRunGuard::MESSAGE) {
                $run->error_message = Str::limit($e->getMessage(), 65000, '');
            }
            $run->save();

            $this->runDetailMongo->upsert((int) $run->id, [
                'error_message' => Str::limit($e->getMessage(), 65000, ''),
                'error_stack' => Str::limit($e->getTraceAsString(), 65000, ''),
                'sql_snapshot' => null,
                'output_summary' => null,
                'input_summary' => null,
            ]);

            $this->dfCache->setRunStatus((int) $run->id, 'failed', [
                'duration_ms' => $durationMs,
                'error' => Str::limit($e->getMessage(), 200, ''),
            ]);

            DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->update([
                'last_run_time' => $run->end_time,
                'last_run_status' => 'failed',
            ]);
        }
    }
}
