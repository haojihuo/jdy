<?php

namespace App\Services\DataFactory;

use App\Models\DfFlow;
use App\Models\DfFlowRun;
use App\Models\DfFlowSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Company, flow, run and schedule ownership for formal execution.
 * Output-table rules stay in OutputTableOwnershipGuard.
 */
class RunCompanyContextGuard
{
    public const MISSING_COMPANY_ID = 'MISSING_COMPANY_ID';

    public const FLOW_NOT_FOUND = 'FLOW_NOT_FOUND';

    public const COMPANY_FLOW_MISMATCH = 'COMPANY_FLOW_MISMATCH';

    public const APP_FLOW_MISMATCH = 'APP_FLOW_MISMATCH';

    public const RUN_LOG_NOT_FOUND = 'RUN_LOG_NOT_FOUND';

    public const RUN_LOG_FLOW_MISMATCH = 'RUN_LOG_FLOW_MISMATCH';

    public const RUN_LOG_APP_MISMATCH = 'RUN_LOG_APP_MISMATCH';

    public const RUN_LOG_COMPANY_MISMATCH = 'RUN_LOG_COMPANY_MISMATCH';

    public const SCHEDULE_NOT_FOUND = 'SCHEDULE_NOT_FOUND';

    public const SCHEDULE_COMPANY_MISMATCH = 'SCHEDULE_COMPANY_MISMATCH';

    public function assertRequestCompany(?int $companyId, int $appId, int $flowId): void
    {
        if ($companyId === null || $companyId < 1) {
            throw new RunCompanyContextException(self::MISSING_COMPANY_ID, (int) $companyId, $flowId, $appId);
        }
    }

    public function assertOwnedFlow(?int $companyId, int $appId, int $flowId, ?object $flow): void
    {
        $this->assertRequestCompany($companyId, $appId, $flowId);
        if ($flow === null) {
            throw new RunCompanyContextException(self::FLOW_NOT_FOUND, (int) $companyId, $flowId, $appId);
        }
        $flowAppId = (int) ($flow->app_id ?? 0);
        $flowCompanyId = is_numeric($flow->company_id ?? null) ? (int) $flow->company_id : 0;
        if ($flowAppId !== $appId) {
            throw new RunCompanyContextException(self::APP_FLOW_MISMATCH, (int) $companyId, $flowId, $appId);
        }
        if ($flowCompanyId < 1 || $flowCompanyId !== (int) $companyId) {
            throw new RunCompanyContextException(self::COMPANY_FLOW_MISMATCH, (int) $companyId, $flowId, $appId);
        }
    }

    public function assertParentRun(?int $companyId, int $appId, int $flowId, ?object $parent): void
    {
        $this->assertRequestCompany($companyId, $appId, $flowId);
        if ($parent === null) {
            throw new RunCompanyContextException(self::RUN_LOG_NOT_FOUND, (int) $companyId, $flowId, $appId);
        }
        $parentId = (int) ($parent->id ?? 0);
        if ((int) ($parent->flow_id ?? 0) !== $flowId) {
            throw new RunCompanyContextException(self::RUN_LOG_FLOW_MISMATCH, (int) $companyId, $flowId, $appId, $parentId);
        }
        if ((int) ($parent->app_id ?? 0) !== $appId) {
            throw new RunCompanyContextException(self::RUN_LOG_APP_MISMATCH, (int) $companyId, $flowId, $appId, $parentId);
        }
        $parentCompanyId = is_numeric($parent->company_id ?? null) ? (int) $parent->company_id : 0;
        if ($parentCompanyId < 1 || $parentCompanyId !== (int) $companyId) {
            throw new RunCompanyContextException(self::RUN_LOG_COMPANY_MISMATCH, (int) $companyId, $flowId, $appId, $parentId);
        }
    }

    public function assertScheduleTask(int $companyId, int $appId, int $flowId, object $schedule, ?object $flow): void
    {
        $scheduleId = (int) ($schedule->id ?? 0);
        $this->assertOwnedFlow($companyId, $appId, $flowId, $flow);
        $scheduleCompanyId = is_numeric($schedule->company_id ?? null) ? (int) $schedule->company_id : 0;
        $flowCompanyId = $flow !== null && is_numeric($flow->company_id ?? null) ? (int) $flow->company_id : 0;
        if ($scheduleCompanyId < 1 || $scheduleCompanyId !== $companyId || $scheduleCompanyId !== $flowCompanyId) {
            throw new RunCompanyContextException(self::SCHEDULE_COMPANY_MISMATCH, $companyId, $flowId, $appId, null, $scheduleId);
        }
        $scheduleAppId = (int) ($schedule->app_id ?? 0);
        $flowAppId = $flow !== null ? (int) ($flow->app_id ?? 0) : 0;
        if ($scheduleAppId !== $appId || $scheduleAppId !== $flowAppId) {
            throw new RunCompanyContextException(self::APP_FLOW_MISMATCH, $companyId, $flowId, $appId, null, $scheduleId);
        }
        if ((int) ($schedule->flow_id ?? 0) !== $flowId || (int) ($schedule->flow_id ?? 0) !== (int) ($flow->id ?? 0)) {
            throw new RunCompanyContextException(self::FLOW_NOT_FOUND, $companyId, $flowId, $appId, null, $scheduleId);
        }
    }

    public function requireOwnedFlow(?int $companyId, int $appId, int $flowId): DfFlow
    {
        $this->assertRequestCompany($companyId, $appId, $flowId);
        $flow = DfFlow::query()->where('id', $flowId)->first();
        $this->assertOwnedFlow($companyId, $appId, $flowId, $flow);

        return $flow;
    }

    public function assertMaterializeAllowed(?int $companyId, int $appId, int $flowId): DfFlow
    {
        return $this->requireOwnedFlow($companyId, $appId, $flowId);
    }

    /**
     * @return array{0: DfFlow, 1: DfFlowRun}
     */
    public function requireRerun(?int $companyId, int $appId, int $flowId, int $parentRunId): array
    {
        $flow = $this->requireOwnedFlow($companyId, $appId, $flowId);
        $parent = DfFlowRun::query()->where('id', $parentRunId)->first();
        $this->assertParentRun($companyId, $appId, $flowId, $parent);

        return [$flow, $parent];
    }

    /**
     * @return array{0: DfFlow, 1: DfFlowSchedule}
     */
    public function requireScheduledHttp(?int $companyId, int $appId, int $flowId): array
    {
        $flow = $this->requireOwnedFlow($companyId, $appId, $flowId);
        $schedule = DfFlowSchedule::query()->where('flow_id', $flowId)->first();
        if ($schedule === null) {
            throw new RunCompanyContextException(self::SCHEDULE_NOT_FOUND, (int) $companyId, $flowId, $appId);
        }
        $this->assertScheduleTask((int) $companyId, $appId, $flowId, $schedule, $flow);

        return [$flow, $schedule];
    }

    public function logRejected(RunCompanyContextException $e): void
    {
        Log::warning('datafactory.run_company_rejected', [
            'code' => $e->errorCode,
            'company_id' => $e->companyId,
            'flow_id' => $e->flowId,
            'app_id' => $e->appId,
            'run_id' => $e->runId,
            'schedule_id' => $e->scheduleId,
            'reason' => $e->errorCode,
        ]);
    }

    public function json(RunCompanyContextException $e): JsonResponse
    {
        $status = match ($e->errorCode) {
            self::MISSING_COMPANY_ID => 400,
            self::FLOW_NOT_FOUND, self::RUN_LOG_NOT_FOUND, self::SCHEDULE_NOT_FOUND => 404,
            default => 403,
        };

        return response()->json([
            'ok' => false,
            'code' => $e->errorCode,
            'message' => $e->getMessage(),
        ], $status);
    }
}

final class RunCompanyContextException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $companyId,
        public readonly int $flowId,
        public readonly int $appId,
        public readonly ?int $runId = null,
        public readonly ?int $scheduleId = null,
    ) {
        parent::__construct($errorCode
            .' company_id='.$companyId
            .' flow_id='.$flowId
            .' app_id='.$appId
            .' run_id='.(string) ($runId ?? '')
            .' schedule_id='.(string) ($scheduleId ?? ''));
    }
}
