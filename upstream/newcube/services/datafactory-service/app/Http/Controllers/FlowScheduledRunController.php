<?php

namespace App\Http\Controllers;

use App\Jobs\ExecuteFlowMaterializeJob;
use App\Models\DfFlow;
use App\Services\DataFactory\FlowRunLogService;
use App\Services\DataFactory\FlowRunnerService;
use App\Services\DataFactory\FlowScheduleService;
use App\Services\DataFactory\RunCompanyContextException;
use App\Services\DataFactory\RunCompanyContextGuard;
use App\Services\Flow\UnpublishedFlowRunGuard;
use App\Support\DataFactoryCompany;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cron-server callback: GET scheduled materialize (X-Cron-Secret, not user Bearer).
 */
class FlowScheduledRunController extends Controller
{
    public function __construct(
        private readonly RunCompanyContextGuard $runContext,
    ) {}

    public function run(
        Request $request,
        int $flowId,
        FlowRunnerService $runner,
        FlowScheduleService $scheduleService,
    ) {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            [$flow, $schedule] = $this->runContext->requireScheduledHttp($companyId, $appId, $flowId);
        } catch (RunCompanyContextException $e) {
            $this->runContext->logRejected($e);

            return $this->runContext->json($e);
        }
        unset($flow);

        if ((int) ($schedule->is_enabled ?? 0) !== 1) {
            return response()->json([
                'ok' => false,
                'message' => "\u{8c03}\u{5ea6}\u{672a}\u{542f}\u{7528}",
            ], 404);
        }

        if (($frozen = \App\Release\CompanyFrozen::why((int) $companyId)) !== null) { // jdy2-freeze: scheduled —— 跳过这次，不补跑
            $scheduleService->markScheduledRun($schedule, Carbon::now(), $scheduleService->computeNextRunAt(true, $schedule->preset_key, $schedule->cron_expression, Carbon::now()));

            return response()->json(['ok' => true, 'skipped' => true, 'message' => '企业已冻结，本次没有运行：'.$frozen]);
        }

        $tx = DB::transaction(function () use ($appId, $flowId, $companyId, $runner) {
            $locked = DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->lockForUpdate()->first();
            if (! $locked) {
                return ['code' => 'not_found'];
            }
            $lockedCompany = is_numeric($locked->company_id ?? null) ? (int) $locked->company_id : 0;
            if ($lockedCompany < 1 || $lockedCompany !== $companyId) {
                return ['code' => 'company'];
            }
            if ($runner->hasActiveRunForFlow($appId, $flowId, $companyId) || $runner->isFlowEditLocked($flowId)) {
                return ['code' => 'conflict'];
            }
            if (UnpublishedFlowRunGuard::isBlocked((int) ($locked->publish_status ?? 0), (int) ($locked->has_unpublished_changes ?? 0))) {
                return ['code' => 'unpublished'];
            }

            $run = $runner->createPendingMaterializeRun(
                $appId,
                $flowId,
                'schedule',
                'scheduled',
                $companyId,
                null,
                null,
            );

            return ['code' => 'ok', 'run' => $run];
        });

        if (($tx['code'] ?? '') === 'company') {
            $rejected = new RunCompanyContextException(
                RunCompanyContextGuard::COMPANY_FLOW_MISMATCH,
                (int) $companyId,
                $flowId,
                $appId,
            );
            $this->runContext->logRejected($rejected);

            return $this->runContext->json($rejected);
        }
        if (($tx['code'] ?? '') === 'not_found') {
            return response()->json([
                'ok' => false,
                'message' => "\u{6570}\u{636e}\u{6d41}\u{4e0d}\u{5b58}\u{5728}",
            ], 404);
        }
        if (($tx['code'] ?? '') === 'conflict') {
            return response()->json([
                'ok' => false,
                'message' => "\u{5f53}\u{524d}\u{6570}\u{636e}\u{6d41}\u{5df2}\u{6709}\u{6267}\u{884c}\u{4e2d}\u{7684}\u{4efb}\u{52a1}",
            ], 409);
        }
        if (($tx['code'] ?? '') === 'unpublished') {
            $blocked = $runner->recordBlockedRun(
                $appId,
                $flowId,
                'schedule',
                'scheduled',
                $companyId,
                null,
                null,
                UnpublishedFlowRunGuard::MESSAGE,
            );
            $next = $scheduleService->computeNextRunAt(
                true,
                $schedule->preset_key,
                $schedule->cron_expression,
                Carbon::now(),
            );
            $scheduleService->markScheduledRun($schedule, Carbon::now(), $next);

            return response()->json([
                'ok' => false,
                'code' => UnpublishedFlowRunGuard::CODE,
                'message' => UnpublishedFlowRunGuard::MESSAGE,
                'data' => app(FlowRunLogService::class)->serializeRun($blocked),
            ], 422);
        }

        /** @var \App\Models\DfFlowRun $run */
        $run = $tx['run'];

        try {
            $materializeQueue = env('DATAFACTORY_FLOW_MATERIALIZE_QUEUE_CONNECTION', 'sync');
            ExecuteFlowMaterializeJob::dispatch((int) $run->id)
                ->onConnection($materializeQueue)
                ->afterResponse();
        } catch (Throwable $e) {
            $runner->markRunSubmissionFailed($run, $e->getMessage());

            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 500);
        }

        $next = $scheduleService->computeNextRunAt(
            true,
            $schedule->preset_key,
            $schedule->cron_expression,
            Carbon::now(),
        );
        $scheduleService->markScheduledRun($schedule, Carbon::now(), $next);

        return response()->json([
            'ok' => true,
            'data' => app(FlowRunLogService::class)->serializeRun($run->fresh()),
        ]);
    }
}
