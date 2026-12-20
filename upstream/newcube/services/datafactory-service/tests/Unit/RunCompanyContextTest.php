<?php

namespace Tests\Unit;

use App\Console\Commands\DataFactoryRunSchedulesCommand;
use App\Http\Controllers\FlowRunLogController;
use App\Http\Controllers\FlowScheduledRunController;
use App\Models\DfFlow;
use App\Models\DfFlowRun;
use App\Models\DfFlowSchedule;
use App\Services\Cache\DataFactoryCacheService;
use App\Services\DataFactory\FlowRunnerService;
use App\Services\Mongo\DataFactoryMongoClient;
use App\Services\Mongo\FlowRunDetailMongoRepository;
use App\Services\Flow\FlowOutputMaterializeService;
use App\Services\DataFactory\FlowScheduleService;
use App\Services\DataFactory\RunCompanyContextException;
use App\Services\DataFactory\RunCompanyContextGuard;
use App\Services\Tenant\TenantDataPlane;
use App\Support\CronCallbackGuard;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Run-entry company checks. No MySQL, no materialize, no physical table changes.
 */
class RunCompanyContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'datafactory.result_storage' => 'tenant_mysql',
            'tenant.db_prefix' => 'company_',
            'datafactory.cron.callback_secret' => 'cron-secret-value',
        ]);
    }

    public function test_manual_missing_company_does_not_create_a_run(): void
    {
        $this->assertManualRejects(null, RunCompanyContextGuard::MISSING_COMPANY_ID, 400);
    }

    public function test_manual_missing_flow_is_rejected(): void
    {
        $guard = new RunCompanyContextGuard;
        $this->expectException(RunCompanyContextException::class);
        $guard->assertOwnedFlow(12, 1, 8, null);
    }

    public function test_manual_company_mismatch_is_rejected_before_the_runner(): void
    {
        $guard = new RunCompanyContextGuard;
        try {
            $guard->assertOwnedFlow(12, 1, 8, $this->flow(1));
            $this->fail('company mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::COMPANY_FLOW_MISMATCH, $e->errorCode);
        }
        $this->assertManualRejects(12, RunCompanyContextGuard::COMPANY_FLOW_MISMATCH, 403);
    }

    public function test_manual_app_mismatch_is_rejected(): void
    {
        $guard = new RunCompanyContextGuard;
        try {
            $guard->assertOwnedFlow(12, 1, 8, $this->flow(12, 9));
            $this->fail('app mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::APP_FLOW_MISMATCH, $e->errorCode);
        }
    }

    public function test_manual_request_body_company_is_not_trusted(): void
    {
        $guard = \Mockery::mock(RunCompanyContextGuard::class)->makePartial();
        $guard->shouldReceive('requireOwnedFlow')->once()->with(null, 1, 8)->andThrow(
            new RunCompanyContextException(RunCompanyContextGuard::MISSING_COMPANY_ID, 0, 8, 1)
        );
        $this->app->instance(RunCompanyContextGuard::class, $guard);
        $runner = $this->runnerNever();
        $request = Request::create('/run', 'POST', ['app_id' => 1, 'company_id' => 1]);
        $response = $this->app->make(FlowRunLogController::class)->run($request, 8, $runner);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringNotContainsString('cron-secret-value', (string) $response->getContent());
    }

    public function test_rerun_rejects_parent_company_flow_app_and_missing_parent(): void
    {
        $guard = new RunCompanyContextGuard;
        $parent = $this->parentRun(4, 1, 8, 99);
        try {
            $guard->assertParentRun(12, 1, 8, $parent);
            $this->fail('parent company mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::RUN_LOG_COMPANY_MISMATCH, $e->errorCode);
        }
        $parent->company_id = 12;
        $parent->flow_id = 9;
        try {
            $guard->assertParentRun(12, 1, 8, $parent);
            $this->fail('parent flow mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::RUN_LOG_FLOW_MISMATCH, $e->errorCode);
        }
        $parent->flow_id = 8;
        $parent->app_id = 3;
        try {
            $guard->assertParentRun(12, 1, 8, $parent);
            $this->fail('parent app mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::RUN_LOG_APP_MISMATCH, $e->errorCode);
        }
        try {
            $guard->assertParentRun(12, 1, 8, null);
            $this->fail('missing parent was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::RUN_LOG_NOT_FOUND, $e->errorCode);
        }

        $mock = \Mockery::mock(RunCompanyContextGuard::class)->makePartial();
        $mock->shouldReceive('requireRerun')->once()->andThrow(
            new RunCompanyContextException(RunCompanyContextGuard::RUN_LOG_COMPANY_MISMATCH, 12, 8, 1, 4)
        );
        $this->app->instance(RunCompanyContextGuard::class, $mock);
        $runner = $this->runnerNever();
        $request = Request::create('/rerun', 'POST', ['app_id' => 1]);
        $request->headers->set('X-Company-Id', '12');
        $response = $this->app->make(FlowRunLogController::class)->rerun($request, 8, 4, $runner);
        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_cron_secret_mismatch_is_rejected_without_leaking_the_secret(): void
    {
        $request = Request::create('/scheduled-run', 'GET', ['app_id' => 1]);
        $request->headers->set('X-Cron-Secret', 'wrong-secret');
        $denied = (new CronCallbackGuard)->authorize($request);
        $this->assertNotNull($denied);
        $this->assertSame(401, $denied->getStatusCode());
        $this->assertStringNotContainsString('cron-secret-value', (string) $denied->getContent());
    }

    public function test_scheduled_http_rejects_company_schedule_and_app_errors(): void
    {
        $guard = new RunCompanyContextGuard;
        $flow = $this->flow(12);
        $schedule = $this->schedule(12, 1, 8);
        try {
            $guard->assertScheduleTask(0, 1, 8, $schedule, $flow);
            $this->fail('missing request company was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::MISSING_COMPANY_ID, $e->errorCode);
        }
        $schedule->company_id = null;
        try {
            $guard->assertScheduleTask(12, 1, 8, $schedule, $flow);
            $this->fail('missing schedule company was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::SCHEDULE_COMPANY_MISMATCH, $e->errorCode);
        }
        $schedule->company_id = 99;
        try {
            $guard->assertScheduleTask(12, 1, 8, $schedule, $flow);
            $this->fail('schedule company mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::SCHEDULE_COMPANY_MISMATCH, $e->errorCode);
        }
        $schedule->company_id = 12;
        try {
            $guard->assertScheduleTask(12, 1, 8, $schedule, $this->flow(1));
            $this->fail('request and flow company mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::COMPANY_FLOW_MISMATCH, $e->errorCode);
        }
        $schedule->app_id = 5;
        try {
            $guard->assertScheduleTask(12, 1, 8, $schedule, $flow);
            $this->fail('schedule app mismatch was accepted');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::APP_FLOW_MISMATCH, $e->errorCode);
        }

        $mock = \Mockery::mock(RunCompanyContextGuard::class)->makePartial();
        $mock->shouldReceive('requireScheduledHttp')->once()->andThrow(
            new RunCompanyContextException(RunCompanyContextGuard::SCHEDULE_COMPANY_MISMATCH, 12, 8, 1, null, 3)
        );
        $this->app->instance(RunCompanyContextGuard::class, $mock);
        $runner = $this->runnerNever();
        $request = Request::create('/scheduled-run', 'GET', ['app_id' => 1]);
        $request->headers->set('X-Company-Id', '12');
        $response = $this->app->make(FlowScheduledRunController::class)->run(
            $request,
            8,
            $runner,
            \Mockery::mock(FlowScheduleService::class),
        );
        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_command_switches_companies_and_clears_a_missing_company(): void
    {
        $seen = [];
        $runner = \Mockery::mock(FlowRunnerService::class);
        $runner->shouldReceive('runMaterialize')->twice()->andReturnUsing(function () use (&$seen) {
            $seen[] = config('database.connections.tenant_mysql.database');

            return new DfFlowRun;
        });
        $marked = [];
        $results = $this->command()->runScheduleBatch(
            [
                $this->schedule(12, 1, 8, 1),
                $this->schedule(1, 1, 9, 2),
                $this->schedule(null, 1, 10, 3),
            ],
            $this->scheduleService($marked),
            $runner,
            $this->app->make(TenantDataPlane::class),
            new RunCompanyContextGuard,
            function (int $flowId): DfFlow {
                $company = $flowId === 9 ? 1 : 12;

                return $this->flow($company, 1, $flowId);
            },
        );
        $this->assertSame(['company_12', 'company_1'], $seen);
        $this->assertSame('OK', $results[0]['code']);
        $this->assertSame('OK', $results[1]['code']);
        $this->assertFalse($results[2]['ok']);
        $this->assertSame(RunCompanyContextGuard::MISSING_COMPANY_ID, $results[2]['code']);
        $this->assertArrayNotHasKey('tenant_mysql', config('database.connections'));
        $this->assertCount(3, $marked);
        $this->assertNotSame($marked[2]['previous'], $marked[2]['next']);
    }

    public function test_command_company_and_app_mismatch_do_not_materialize_and_still_advance(): void
    {
        $runner = $this->runnerNever();
        $marked = [];
        $results = $this->command()->runScheduleBatch(
            [
                $this->schedule(12, 1, 8, 1),
                $this->schedule(12, 4, 8, 2),
            ],
            $this->scheduleService($marked),
            $runner,
            $this->app->make(TenantDataPlane::class),
            new RunCompanyContextGuard,
            function (int $flowId): DfFlow {
                unset($flowId);

                return $this->flow(1, 1, 8);
            },
        );
        $this->assertSame(RunCompanyContextGuard::COMPANY_FLOW_MISMATCH, $results[0]['code']);
        $this->assertSame(RunCompanyContextGuard::APP_FLOW_MISMATCH, $results[1]['code']);
        $this->assertCount(2, $marked);
    }

    public function test_command_schedule_app_mismatch_fails_and_the_next_task_still_runs(): void
    {
        $calls = 0;
        $runner = \Mockery::mock(FlowRunnerService::class);
        $runner->shouldReceive('runMaterialize')->once()->andReturnUsing(function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('materialize failed');
        });
        $runner->shouldReceive('runMaterialize')->once()->andReturnUsing(function () use (&$calls) {
            $calls++;

            return new DfFlowRun;
        });
        $marked = [];
        $good = $this->schedule(12, 1, 8, 1);
        $badApp = $this->schedule(1, 9, 9, 2);
        $results = $this->command()->runScheduleBatch(
            [$good, $badApp, $this->schedule(1, 1, 9, 3)],
            $this->scheduleService($marked),
            $runner,
            $this->app->make(TenantDataPlane::class),
            new RunCompanyContextGuard,
            fn (int $flowId): DfFlow => $this->flow($flowId === 8 ? 12 : 1, 1, $flowId),
        );
        $this->assertSame('RUN_FAILED', $results[0]['code']);
        $this->assertSame(RunCompanyContextGuard::APP_FLOW_MISMATCH, $results[1]['code']);
        $this->assertSame('OK', $results[2]['code']);
        $this->assertSame(2, $calls);
        $this->assertCount(3, $marked);
        $this->assertNotSame($marked[0]['previous'], $marked[0]['next']);
    }

    public function test_runner_rejects_company_errors_before_materialize(): void
    {
        $guard = new RunCompanyContextGuard;
        try {
            $guard->assertOwnedFlow(null, 1, 8, $this->flow(12));
            $this->fail('missing company reached materialize');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::MISSING_COMPANY_ID, $e->errorCode);
        }
        try {
            $guard->assertOwnedFlow(12, 1, 8, $this->flow(1));
            $this->fail('company mismatch reached materialize');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::COMPANY_FLOW_MISMATCH, $e->errorCode);
        }
        try {
            $guard->assertOwnedFlow(12, 1, 8, $this->flow(12, 2));
            $this->fail('app mismatch reached materialize');
        } catch (RunCompanyContextException $e) {
            $this->assertSame(RunCompanyContextGuard::APP_FLOW_MISMATCH, $e->errorCode);
        }

        $mock = \Mockery::mock(RunCompanyContextGuard::class);
        $mock->shouldReceive('assertMaterializeAllowed')->once()->andThrow(
            new RunCompanyContextException(RunCompanyContextGuard::COMPANY_FLOW_MISMATCH, 12, 8, 1)
        );
        $materialize = \Mockery::mock(FlowOutputMaterializeService::class);
        $materialize->shouldReceive('materialize')->never();
        $runner = new FlowRunnerService(
            $materialize,
            $this->app->make(TenantDataPlane::class),
            new DataFactoryCacheService,
            new FlowRunDetailMongoRepository(new DataFactoryMongoClient),
            $mock,
        );
        $this->expectException(RunCompanyContextException::class);
        $runner->runMaterialize(1, 8, 'manual', 'manual', 12, null, null);
    }

    public function test_valid_company_is_required_before_materialize_and_success_is_after_it(): void
    {
        $guard = new RunCompanyContextGuard;
        $guard->assertOwnedFlow(12, 1, 8, $this->flow(12));
        $runner = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/DataFactory/FlowRunnerService.php');
        $runAt = strpos($runner, 'public function runMaterialize(');
        $newRun = strpos($runner, 'private function newRunRecord(');
        $sync = substr($runner, (int) $runAt, (int) $newRun - (int) $runAt);
        $this->assertLessThan(strpos($sync, 'newRunRecord('), strpos($sync, 'assertMaterializeAllowed'));
        $this->assertLessThan(strpos($sync, 'acquireFlowRunLock'), strpos($sync, 'UnpublishedFlowRunGuard::isBlocked'));
        $finalizeAt = strpos($runner, 'private function finalizeMaterializeOnRun(');
        $finalize = substr($runner, (int) $finalizeAt);
        $this->assertLessThan(strpos($finalize, '$this->materialize->materialize'), strpos($finalize, 'assertMaterializeAllowed'));
        $this->assertLessThan(strpos($finalize, '$this->materialize->materialize'), strpos($finalize, 'UnpublishedFlowRunGuard::isBlocked'));
        $this->assertLessThan(strpos($finalize, "status = 'success'"), strpos($finalize, '$this->materialize->materialize'));
        $this->assertLessThan(strpos($finalize, "status = 'failed'"), strpos($finalize, "status = 'success'"));
    }

    public function test_materialize_still_reaches_the_output_table_guard_and_unpublished_check_stays(): void
    {
        $materialize = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/FlowOutputMaterializeService.php');
        $provisioner = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/OutputResultTableProvisioner.php');
        $guard = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/OutputTableOwnershipGuard.php');
        $this->assertStringNotContainsString('UnpublishedFlowRunGuard', $materialize);
        $this->assertStringContainsString('ensureForOutputNode', $materialize);
        $this->assertStringContainsString('assertReadyForMutation', $provisioner);
        $this->assertStringContainsString('function assertFacts', $guard);
        $this->assertStringNotContainsString('DEFAULT_COMPANY_ID', $guard);
    }

    private function assertManualRejects(?int $companyId, string $code, int $status): void
    {
        $guard = \Mockery::mock(RunCompanyContextGuard::class)->makePartial();
        $guard->shouldReceive('requireOwnedFlow')->once()->with($companyId, 1, 8)->andThrow(
            new RunCompanyContextException($code, (int) $companyId, 8, 1)
        );
        $this->app->instance(RunCompanyContextGuard::class, $guard);
        $request = Request::create('/run', 'POST', ['app_id' => 1]);
        if ($companyId !== null) {
            $request->headers->set('X-Company-Id', (string) $companyId);
        }
        $response = $this->app->make(FlowRunLogController::class)->run($request, 8, $this->runnerNever());
        $this->assertSame($status, $response->getStatusCode());
        $body = (string) $response->getContent();
        $this->assertStringContainsString($code, $body);
        $this->assertStringNotContainsString('output_row_count', $body);
    }

    private function runnerNever(): FlowRunnerService
    {
        $runner = \Mockery::mock(FlowRunnerService::class);
        $runner->shouldReceive('createPendingMaterializeRun')->never();
        $runner->shouldReceive('runMaterialize')->never();
        $runner->shouldReceive('recordBlockedRun')->never();

        return $runner;
    }

    private function command(): DataFactoryRunSchedulesCommand
    {
        return $this->app->make(DataFactoryRunSchedulesCommand::class);
    }

    /**
     * @param  list<array{previous: string, next: string}>  $marked
     */
    private function scheduleService(array &$marked): FlowScheduleService
    {
        $service = \Mockery::mock(FlowScheduleService::class);
        $service->shouldReceive('computeNextRunAt')->andReturnUsing(function (bool $enabled, ?string $preset, ?string $cron, Carbon $from): Carbon {
            unset($enabled, $preset, $cron);

            return $from->copy()->addMinutes(5);
        });
        $service->shouldReceive('markScheduledRun')->andReturnUsing(function (object $schedule, Carbon $ranAt, ?Carbon $next) use (&$marked): void {
            unset($ranAt);
            $marked[] = [
                'previous' => (string) ($schedule->next_run_at ?? ''),
                'next' => $next !== null ? $next->toIso8601String() : '',
            ];
        });

        return $service;
    }

    private function flow(int $companyId, int $appId = 1, int $id = 8): DfFlow
    {
        $flow = new DfFlow;
        $flow->id = $id;
        $flow->app_id = $appId;
        $flow->company_id = $companyId;
        $flow->publish_status = 1;
        $flow->has_unpublished_changes = 0;

        return $flow;
    }

    private function parentRun(int $id, int $appId, int $flowId, int $companyId): DfFlowRun
    {
        $run = new DfFlowRun;
        $run->id = $id;
        $run->app_id = $appId;
        $run->flow_id = $flowId;
        $run->company_id = $companyId;

        return $run;
    }

    private function schedule(?int $companyId, int $appId, int $flowId, int $id = 1): DfFlowSchedule
    {
        $schedule = new DfFlowSchedule;
        $schedule->id = $id;
        $schedule->app_id = $appId;
        $schedule->flow_id = $flowId;
        $schedule->company_id = $companyId;
        $schedule->preset_key = 'every_5m';
        $schedule->is_enabled = 1;
        $schedule->next_run_at = Carbon::now()->subMinute();

        return $schedule;
    }
}
