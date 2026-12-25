<?php

namespace App\Console\Commands;

use App\Services\DataFactory\FlowRunnerService;
use App\Services\DataFactory\FlowScheduleService;
use App\Services\DataFactory\RunCompanyContextException;
use App\Services\DataFactory\RunCompanyContextGuard;
use App\Services\Tenant\TenantDataPlane;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 数据工厂调度守护：执行到期的 df_flow_schedules 并推进 next_run_at。
 */
class DataFactoryRunSchedulesCommand extends Command
{
    protected $signature = 'data-factory:run-schedules';

    protected $description = 'Run due data-factory flow schedules (materialize output)';

    public function handle(
        FlowScheduleService $scheduleService,
        FlowRunnerService $runner,
        TenantDataPlane $dataPlane,
        RunCompanyContextGuard $runContext,
    ): int {
        if ((bool) config('datafactory.cron.sync_enabled', false)) {
            $this->info('skipped: CRON_SYNC_ENABLED (dedicated cron server owns triggers)');

            return self::SUCCESS;
        }

        $due = $scheduleService->listDueSchedules(40);
        if ($due->isEmpty()) {
            return self::SUCCESS;
        }

        $this->runScheduleBatch($due, $scheduleService, $runner, $dataPlane, $runContext);

        return self::SUCCESS;
    }

    /**
     * Each schedule gets its own company context. A failure advances next_run_at and does not materialize.
     *
     * @param  iterable<int, object>  $due
     * @param  callable(int): ?object|null  $flowFinder
     * @return list<array{schedule_id: int, ok: bool, code: string}>
     */
    public function runScheduleBatch(
        iterable $due,
        FlowScheduleService $scheduleService,
        FlowRunnerService $runner,
        TenantDataPlane $dataPlane,
        RunCompanyContextGuard $runContext,
        ?callable $flowFinder = null,
    ): array {
        $results = [];
        foreach ($due as $schedule) {
            $scheduleId = (int) ($schedule->id ?? 0);
            $appId = (int) ($schedule->app_id ?? 0);
            $flowId = (int) ($schedule->flow_id ?? 0);
            $companyId = is_numeric($schedule->company_id ?? null) ? (int) $schedule->company_id : 0;
            $ok = true;
            $code = 'OK';
            try {
                if ($companyId < 1) {
                    try {
                        $dataPlane->configureForCompany(null);
                    } catch (Throwable) {
                        // Missing company clears tenant_mysql.
                    }
                    throw new RunCompanyContextException(
                        RunCompanyContextGuard::MISSING_COMPANY_ID,
                        0,
                        $flowId,
                        $appId,
                        null,
                        $scheduleId,
                    );
                }
                \App\Release\CompanyFrozen::check($companyId); // jdy2-freeze: schedules —— 下面记一条日志、排到下一次
                $dataPlane->configureForCompany($companyId);
                $flow = $flowFinder !== null
                    ? $flowFinder($flowId)
                    : \App\Models\DfFlow::query()->where('id', $flowId)->first();
                $runContext->assertScheduleTask($companyId, $appId, $flowId, $schedule, $flow);
                $runner->runMaterialize($appId, $flowId, 'schedule', 'scheduled', $companyId, null, null);
            } catch (Throwable $e) {
                $ok = false;
                $code = $e instanceof RunCompanyContextException ? $e->errorCode : ($e instanceof \App\Release\CompanyFrozen ? 'COMPANY_FROZEN' : 'RUN_FAILED');
                try {
                    $dataPlane->configureForCompany(null);
                } catch (Throwable) {
                    // The next schedule configures its own company.
                }
                if ($e instanceof RunCompanyContextException) {
                    $runContext->logRejected($e);
                }
                Log::warning('datafactory.schedule_run_failed', [
                    'code' => $code,
                    'company_id' => $companyId,
                    'flow_id' => $flowId,
                    'app_id' => $appId,
                    'schedule_id' => $scheduleId,
                    'reason' => $code,
                ]);
                try {
                    $this->error('schedule '.$scheduleId.' failed: '.$code);
                } catch (Throwable) {
                    // Artisan output is unavailable when the batch is called directly.
                }
            }
            $next = $scheduleService->computeNextRunAt(
                true,
                isset($schedule->preset_key) ? (string) $schedule->preset_key : null,
                isset($schedule->cron_expression) ? (string) $schedule->cron_expression : null,
                Carbon::now(),
            );
            $scheduleService->markScheduledRun($schedule, Carbon::now(), $next);
            $results[] = [
                'schedule_id' => $scheduleId,
                'ok' => $ok,
                'code' => $code,
            ];
        }

        return $results;
    }
}
