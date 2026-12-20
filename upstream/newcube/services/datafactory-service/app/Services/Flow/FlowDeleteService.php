<?php

namespace App\Services\Flow;

use App\Models\DfFlow;
use App\Models\DfFlowNode;
use App\Models\DfNodeAggregateConfig;
use App\Models\DfNodeFilterConfig;
use App\Models\DfNodeInputConfig;
use App\Models\DfNodeJoinConfig;
use App\Models\DfNodeOutputConfig;
use App\Models\DfResultTable;
use App\Models\DfResultTableField;
use App\Models\DfFlowSchedule;
use App\Services\Audit\DataFactoryAuditLogger;
use App\Services\Cache\DataFactoryCacheService;
use App\Services\DataFactory\Cron\CronServerClient;
use App\Services\DataFactory\Cron\CronTaskPayloadFactory;
use App\Services\Mongo\FlowRunLogMongoRepository;
use App\Services\Tenant\TenantDataPlane;
use App\Support\CompanyScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 删除数据流：事务内清理元数据与审计；事务提交后按需 DROP 物理结果表（数据面连接）。
 */
final class FlowDeleteService
{
    public function __construct(
        private readonly DataFactoryAuditLogger $auditLogger,
        private readonly TenantDataPlane $dataPlane,
        private readonly DataFactoryCacheService $dfCache,
        private readonly FlowRunLogMongoRepository $runLogMongo,
        private readonly CronServerClient $cronServerClient,
        private readonly CronTaskPayloadFactory $cronTaskPayloadFactory,
        private readonly OutputTableOwnershipGuard $ownershipGuard,
    ) {}

    /**
     * @return array{flow_name: string, flow_code: string, dropped_tables: list<string>}
     *
     * @throws ModelNotFoundException
     */
    public function delete(
        int $appId,
        int $flowId,
        ?int $companyId,
        ?int $operatorId,
        bool $dropPhysicalTables,
        ?string $requestIp,
        ?string $authorization = null,
    ): array {
        $flow = CompanyScope::findFlow($appId, $flowId, $companyId);
        if (! $flow) {
            throw (new ModelNotFoundException)->setModel(\App\Models\DfFlow::class, [$flowId]);
        }

        $flowName = (string) $flow->flow_name;
        $flowCode = (string) $flow->flow_code;
        $tenantId = $flow->tenant_id;
        $resolvedCompanyId = $companyId ?? (is_numeric($flow->company_id ?? null) ? (int) $flow->company_id : null);

        $physicalTables = $this->collectPhysicalTableNames($appId, $flowId, $resolvedCompanyId);
        $tablesToDrop = [];
        if ($dropPhysicalTables) {
            $companyForDrop = (int) ($resolvedCompanyId ?? 0);
            $tablesToDrop = $this->tablesAllowedToDrop($companyForDrop, $appId, $flowId, $physicalTables);
        }

        if ((bool) config('datafactory.cron.sync_enabled', false)) {
            $schedule = DfFlowSchedule::query()->where('flow_id', $flowId)->where('app_id', $appId)->first();
            $payload = $this->cronTaskPayloadFactory->make(
                $flow,
                false,
                $schedule?->preset_key,
                $schedule?->cron_expression,
                $resolvedCompanyId,
            );
            $this->cronServerClient->upsertFactoryTasks($payload, (string) $authorization);
        }

        $meta = DB::transaction(function () use ($appId, $flowId, $flowName, $flowCode, $tenantId, $operatorId, $requestIp, $physicalTables, $dropPhysicalTables): array {
            $this->deleteFlowGraphMetadata($flowId);

            DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->delete();

            $detail = [
                'flow_name' => $flowName,
                'flow_code' => $flowCode,
                'drop_physical_tables' => $dropPhysicalTables,
                'physical_tables_planned' => $physicalTables,
            ];

            $this->auditLogger->log(
                $appId,
                'flow.delete',
                'flow',
                $flowId,
                $tenantId,
                $operatorId,
                $requestIp,
                $detail,
            );

            return [
                'flow_name' => $flowName,
                'flow_code' => $flowCode,
                'dropped_tables' => $physicalTables,
            ];
        });

        $this->dfCache->forgetFlowCanvas($flowId);
        $this->dfCache->forgetQuota($appId, $resolvedCompanyId);

        try {
            $this->runLogMongo->deleteByFlowId($flowId);
        } catch (\Throwable) {
            // MongoDB cleanup is best-effort
        }

        $dropped = [];
        if ($tablesToDrop !== []) {
            $dropped = $this->dropOwnedPhysicalTables((int) $resolvedCompanyId, $appId, $flowId, $tablesToDrop, true); // jdy2-k1: tables verified before flow delete
        }

        return [
            'flow_name' => $meta['flow_name'],
            'flow_code' => $meta['flow_code'],
            'dropped_tables' => $dropped,
        ];
    }

    /**
     * @return list<string>
     */
    private function collectPhysicalTableNames(int $appId, int $flowId, ?int $companyId): array
    {
        $names = [];

        $registryQ = DfResultTable::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId);
        CompanyScope::applyCompany($registryQ, $companyId);
        foreach ($registryQ->pluck('table_name') as $t) {
            $t = is_string($t) ? trim($t) : '';
            if ($t !== '') {
                $names[] = $t;
            }
        }

        $fromOutput = DfNodeOutputConfig::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->pluck('target_table_name');
        foreach ($fromOutput as $t) {
            $t = is_string($t) ? trim($t) : '';
            if ($t !== '') {
                $names[] = $t;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Unregistered names are skipped. Any other ownership failure aborts before a drop.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    public function tablesAllowedToDrop(int $companyId, int $appId, int $flowId, array $tables): array
    {
        $allowed = [];
        foreach ($tables as $table) {
            $table = trim((string) $table);
            if ($table === '') {
                continue;
            }
            try {
                $this->ownershipGuard->assertPhysicalDeleteAllowed($companyId, $appId, $flowId, [$table]);
            } catch (OutputTableOwnershipException $e) {
                if ($e->reason === OutputTableOwnershipGuard::REASON_UNREGISTERED) {
                    continue;
                }
                throw $e;
            }
            $allowed[] = $table;
        }

        return $allowed;
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    public function dropOwnedPhysicalTables(int $companyId, int $appId, int $flowId, array $tables, bool $verified = false): array
    {
        // jdy2-k1: verified drop —— delete() 在删流之前已核过归属，删流后再核必报 flow mismatch
        $allowed = $verified ? array_values($tables) : $this->tablesAllowedToDrop($companyId, $appId, $flowId, $tables);
        if ($allowed === []) {
            return [];
        }
        $this->dataPlane->configureForCompany($companyId);
        $conn = $this->dataPlane->dataConnection($companyId);
        $dropped = [];
        foreach ($allowed as $table) {
            if (! $this->isSafeMysqlTableName($table)) {
                throw new OutputTableOwnershipException(
                    OutputTableOwnershipGuard::REASON_UNSAFE_NAME,
                    $companyId,
                    $flowId,
                    $table,
                );
            }
            try {
                Schema::connection($conn)->dropIfExists($table);
                $dropped[] = $table;
            } catch (Throwable $e) {
                Log::error('datafactory.delete_flow_drop_table_failed', [
                    'table' => $table,
                    'flow_id' => $flowId,
                    'connection' => $conn,
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }
        }

        return $dropped;
    }

    private function isSafeMysqlTableName(string $name): bool
    {
        if ($name === '' || strlen($name) > 64) {
            return false;
        }

        return (bool) preg_match('/^[a-zA-Z0-9_]+$/', $name);
    }

    private function deleteFlowGraphMetadata(int $flowId): void
    {
        DB::table('df_flow_run_logs')->where('flow_id', $flowId)->delete();
        DB::table('df_flow_runs')->where('flow_id', $flowId)->delete();
        DB::table('df_flow_schedules')->where('flow_id', $flowId)->delete();

        $resultTableIds = DfResultTable::query()->where('flow_id', $flowId)->pluck('id');
        if ($resultTableIds->isNotEmpty()) {
            DfResultTableField::query()->whereIn('result_table_id', $resultTableIds)->delete();
            DfResultTable::query()->where('flow_id', $flowId)->delete();
        }

        DB::table('df_flow_edges')->where('flow_id', $flowId)->delete();

        DfNodeInputConfig::query()->where('flow_id', $flowId)->delete();
        DfNodeJoinConfig::query()->where('flow_id', $flowId)->delete();
        DfNodeAggregateConfig::query()->where('flow_id', $flowId)->delete();
        DfNodeFilterConfig::query()->where('flow_id', $flowId)->delete();
        DfNodeOutputConfig::query()->where('flow_id', $flowId)->delete();

        DfFlowNode::query()->where('flow_id', $flowId)->delete();
    }
}
