<?php

namespace App\Services\Flow;

use App\Models\DfFlow;
use App\Models\DfFlowRun;
use App\Services\Cache\DataFactoryCacheService;
use App\Support\CompanyScope;
use App\Services\Audit\DataFactoryAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 数据流发布：校验 → 物化样例/刷新输出表数据 → 更新发布版本与状态。
 */
final class FlowPublishService
{
    public function __construct(
        private readonly FlowGraphPublishValidator $validator,
        private readonly FlowOutputMaterializeService $materialize,
        private readonly DataFactoryAuditLogger $auditLogger,
        private readonly DataFactoryCacheService $dfCache,
    ) {}

    /**
     * @return array{
     *     flow_id: int,
     *     publish_status: int,
     *     publish_version: int,
     *     published_at: string|null,
     *     materialize: array{inserted: int, table: string}
     * }
     */
    public function publish(int $appId, int $flowId, ?int $companyId = null, ?int $operatorId = null, ?string $requestIp = null): array
    {
        if (! $this->dfCache->acquireFlowEditLock($flowId)) {
            throw ValidationException::withMessages([
                'flow_id' => "\u{5f53}\u{524d}\u{6570}\u{636e}\u{6d41}\u{6b63}\u{5728}\u{4fdd}\u{5b58}\u{6216}\u{53d1}\u{5e03}\u{ff0c}\u{8bf7}\u{7a0d}\u{540e}\u{518d}\u{8bd5}",
            ]);
        }

        try {
        $revision = DB::transaction(function () use ($appId, $flowId, $companyId): int {
            $flow = CompanyScope::findFlowOrFail($appId, $flowId, $companyId);
            $flow = DfFlow::query()->where('id', $flow->id)->lockForUpdate()->firstOrFail();
            if ($this->dfCache->getFlowRunLockHolder($flowId) !== null || $this->hasActiveRun($appId, $flowId, $companyId)) {
                throw ValidationException::withMessages([
                    'flow_id' => "\u{5f53}\u{524d}\u{6570}\u{636e}\u{6d41}\u{6b63}\u{5728}\u{6267}\u{884c}\u{ff0c}\u{8bf7}\u{7a0d}\u{540e}\u{518d}\u{53d1}\u{5e03}",
                ]);
            }

            return (int) ($flow->draft_revision ?? 0);
        });

        $this->validator->validate($appId, $flowId, $companyId);

        $mat = $this->materialize->materialize($appId, $flowId, $companyId);

        DB::transaction(function () use ($appId, $flowId, $companyId, $revision): void {
            $flow = CompanyScope::findFlowOrFail($appId, $flowId, $companyId);
            $flow = DfFlow::query()->where('id', $flow->id)->lockForUpdate()->firstOrFail();
            if ((int) ($flow->draft_revision ?? 0) !== $revision) {
                throw ValidationException::withMessages([
                    'flow_id' => "\u{53d1}\u{5e03}\u{8fc7}\u{7a0b}\u{4e2d}\u{6d41}\u{7a0b}\u{8349}\u{7a3f}\u{5df2}\u{53d8}\u{5316}\u{ff0c}\u{8bf7}\u{91cd}\u{65b0}\u{53d1}\u{5e03}",
                ]);
            }
            $flow->publish_status = 1;
            $ver = (int) ($flow->publish_version ?? 0);
            $flow->publish_version = $ver + 1;
            $flow->published_at = now();
            $flow->has_unpublished_changes = 0;
            $flow->save();
        });
        } finally {
            $this->dfCache->releaseFlowEditLock($flowId);
        }

        $flow = CompanyScope::findFlowOrFail($appId, $flowId, $companyId);

        $this->dfCache->forgetFlowCanvas($flowId);

        $this->auditLogger->log(
            $appId,
            'flow.publish',
            'flow',
            $flowId,
            $flow->tenant_id !== null ? (int) $flow->tenant_id : null,
            $operatorId,
            $requestIp,
            [
                'flow_name' => (string) $flow->flow_name,
                'flow_code' => (string) $flow->flow_code,
                'publish_version' => (int) ($flow->publish_version ?? 0),
                'materialize_table' => (string) ($mat['table'] ?? ''),
                'materialize_inserted' => (int) ($mat['inserted'] ?? 0),
            ],
        );

        return [
            'flow_id' => $flowId,
            'publish_status' => (int) ($flow->publish_status ?? 0),
            'publish_version' => (int) ($flow->publish_version ?? 0),
            'published_at' => $flow->published_at?->toIso8601String(),
            'materialize' => $mat,
        ];
    }

    private function hasActiveRun(int $appId, int $flowId, ?int $companyId): bool
    {
        \App\Support\Jdy2FlowRunHealer::failStaleRuns($appId, $flowId); // jdy2-audit: Z-084 heal stale runs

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
}
