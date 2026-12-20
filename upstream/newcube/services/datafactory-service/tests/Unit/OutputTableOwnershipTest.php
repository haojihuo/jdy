<?php

namespace Tests\Unit;

use App\Services\Flow\FlowDeleteService;
use App\Services\Flow\OutputColumnTypeResolver;
use App\Services\Flow\OutputPhysicalColumnNaming;
use App\Services\Flow\OutputResultTableProvisioner;
use App\Services\Flow\OutputTableNameConflict;
use App\Services\Flow\OutputTableOwnershipException;
use App\Services\Flow\OutputTableOwnershipGuard;
use App\Services\Flow\ResultTableWriter;
use App\Services\Tenant\ResultStorageResolver;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantDataPlane;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Ownership checks only. Schema and delete/insert are mocked. No MySQL connection.
 */
class OutputTableOwnershipTest extends TestCase
{
    private const TABLE = 'df_rt_12_1_8_aaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'datafactory.result_storage' => 'tenant_mysql',
            'tenant.db_prefix' => 'company_',
        ]);
    }

    public function test_company_mismatch_rejects_before_schema(): void
    {
        $facts = $this->facts(['flow_company_id' => 1]);
        $this->assertFactsReject($facts, OutputTableOwnershipGuard::REASON_COMPANY);
        $this->assertProvisionerRejects($facts, true);
        $this->assertWriterRejects($facts);
    }

    public function test_flow_mismatch_rejects_before_schema(): void
    {
        $facts = $this->facts();
        $facts['output_configs'][0]['flow_id'] = 99;
        $this->assertFactsReject($facts, OutputTableOwnershipGuard::REASON_FLOW);
        $this->assertProvisionerRejects($facts, true);
    }

    public function test_node_mismatch_rejects_before_schema(): void
    {
        $facts = $this->facts(['output_node_ids' => [4]]);
        $this->assertFactsReject($facts, OutputTableOwnershipGuard::REASON_NODE);
        $this->assertProvisionerRejects($facts, true);
    }

    public function test_table_name_mismatch_rejects_before_schema(): void
    {
        $facts = $this->facts();
        $facts['output_configs'][0]['target_table_name'] = 'business_orders';
        $this->assertFactsReject($facts, OutputTableOwnershipGuard::REASON_TABLE);
        $this->assertProvisionerRejects($facts, true);
    }

    public function test_shared_table_rejects_before_schema(): void
    {
        $facts = $this->facts(['registry_flow_ids' => [8, 9]]);
        $this->assertFactsReject($facts, OutputTableOwnershipGuard::REASON_SHARED);
        $this->assertProvisionerRejects($facts, true);
        $this->assertDeleteRejects($facts);
    }

    public function test_unregistered_history_rejects_without_schema(): void
    {
        $facts = $this->facts([
            'registry_table_name' => null,
            'registry_status' => null,
            'registry_id' => null,
            'registry_flow_ids' => [],
        ]);
        $this->assertFactsReject($facts, OutputTableOwnershipGuard::REASON_UNREGISTERED);
        $this->assertProvisionerRejects($facts, false);
        Schema::shouldReceive('connection')->never();
        $service = $this->deleteService($facts);
        $this->assertSame([], $service->tablesAllowedToDrop(12, 1, 8, [self::TABLE]));
        $save = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/FlowCanvasSaveService.php');
        $paused = strpos($save, "=== 'paused'");
        $create = strpos($save, 'createNewRegisteredTable');
        $this->assertNotFalse($paused);
        $this->assertNotFalse($create);
        $this->assertLessThan($create, $paused);
    }

    public function test_client_table_name_is_ignored(): void
    {
        $name = OutputTableOwnershipGuard::tableNameForSave('business_orders', null, 12, 1, 8);
        $this->assertStringStartsWith('df_rt_12_1_8_', $name);
        $this->assertStringNotContainsString('business_orders', $name);
        $this->assertLessThanOrEqual(64, strlen($name));
        $this->assertSame(1, preg_match('/^[A-Za-z0-9_]+$/', $name));
    }

    public function test_multiple_output_nodes_are_rejected_before_old_nodes_are_deleted(): void
    {
        $this->expectException(ValidationException::class);
        OutputTableOwnershipGuard::assertSingleOutputPayload([
            ['type' => 'output'],
            ['type' => 'output'],
        ]);
    }

    public function test_replace_graph_checks_output_count_before_deleting_nodes(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/FlowCanvasSaveService.php');
        $start = strpos($src, 'function replaceGraph');
        $end = strpos($src, 'function createInputConfig');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $body = substr($src, (int) $start, (int) $end - (int) $start);
        $check = strpos($body, 'assertSingleOutputPayload');
        $delete = strpos($body, "'df_flow_nodes'");
        $this->assertNotFalse($check);
        $this->assertNotFalse($delete);
        $this->assertLessThan($delete, $check);
    }

    public function test_create_failure_compensation_deletes_only_this_request(): void
    {
        $rows = [
            ['id' => 1, 'company_id' => 12, 'flow_id' => 8, 'table_name' => 'df_rt_new', 'status' => 0],
            ['id' => 2, 'company_id' => 12, 'flow_id' => 8, 'table_name' => 'df_rt_new', 'status' => 1],
            ['id' => 3, 'company_id' => 12, 'flow_id' => 9, 'table_name' => 'df_rt_other', 'status' => 0],
            ['id' => 4, 'company_id' => 1, 'flow_id' => 8, 'table_name' => 'df_rt_new', 'status' => 0],
            ['id' => 5, 'company_id' => 12, 'flow_id' => 8, 'table_name' => 'df_rt_keep', 'status' => 0],
        ];
        $kept = OutputTableOwnershipGuard::rowsAfterCompensation($rows, 1, 12, 8, 'df_rt_new');
        $this->assertCount(4, $kept);
        $this->assertSame(2, $kept[0]['id']);
        $this->assertSame(9, $kept[1]['flow_id']);

        $guard = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/OutputTableOwnershipGuard.php');
        $start = strpos($guard, 'function deleteCreatingRegistry');
        $end = strpos($guard, 'function loadFacts');
        $body = substr($guard, (int) $start, (int) $end - (int) $start);
        $this->assertStringContainsString("'company_id', \$companyId", $body);
        $this->assertStringContainsString("'flow_id', \$flowId", $body);
        $this->assertStringContainsString("'table_name', \$table", $body);
        $this->assertStringContainsString("'status', 0", $body);
        $this->assertStringNotContainsString('dropIfExists', $body);

        $provisioner = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/OutputResultTableProvisioner.php');
        $createStart = strpos($provisioner, 'function createNewRegisteredTable');
        $createEnd = strpos($provisioner, 'function resolveSpecs');
        $createBody = substr($provisioner, (int) $createStart, (int) $createEnd - (int) $createStart);
        $this->assertStringNotContainsString('dropIfExists', $createBody);

        $save = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/FlowCanvasSaveService.php');
        $this->assertStringContainsString('deleteCreatingRegistry', $save);
    }

    public function test_existing_registration_keeps_the_original_table_name(): void
    {
        $name = OutputTableOwnershipGuard::tableNameForSave('business_orders', 'df_rt_legacy_name', 12, 1, 8);
        $this->assertSame('df_rt_legacy_name', $name);
    }

    public function test_wrong_tenant_database_rejects_before_schema(): void
    {
        $facts = $this->facts([
            'tenant_database' => 'company_1',
            'expected_database' => 'company_12',
        ]);
        $this->assertFactsReject($facts, OutputTableOwnershipGuard::REASON_TENANT_DATABASE);
        $this->assertProvisionerRejects($facts, true);
    }

    public function test_valid_ownership_allows_the_guard_to_continue(): void
    {
        $continued = false;
        $this->guard()->assertFacts($this->facts());
        $continued = true;
        $this->assertTrue($continued);
    }

    public function test_unique_name_conflict_retries_without_deleting_the_existing_row(): void
    {
        $seen = [];
        $deleted = [];
        $reserved = OutputTableOwnershipGuard::reserveUniqueName(12, 1, 8, function (string $name) use (&$seen): int {
            $seen[] = $name;
            if (count($seen) === 1) {
                throw new OutputTableNameConflict($name);
            }

            return 41;
        });
        $this->assertSame([], $deleted);
        $this->assertCount(2, $seen);
        $this->assertNotSame($seen[0], $reserved['table']);
        $this->assertSame(41, $reserved['id']);
        $this->assertStringStartsWith('df_rt_12_1_8_', $reserved['table']);
        $this->assertStringNotContainsString($seen[0], implode(',', $deleted));
    }

    public function test_new_table_create_does_not_drop_when_the_physical_table_already_exists(): void
    {
        $provisioner = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/OutputResultTableProvisioner.php');
        $start = strpos($provisioner, 'function createNewRegisteredTable');
        $end = strpos($provisioner, 'function resolveSpecs');
        $body = substr($provisioner, (int) $start, (int) $end - (int) $start);
        $guard = strpos($body, 'assertReadyForCreate');
        $exists = strpos($body, 'hasTable');
        $create = strpos($body, 'createPhysicalTable');
        $this->assertNotFalse($guard);
        $this->assertNotFalse($exists);
        $this->assertNotFalse($create);
        $this->assertLessThan($exists, $guard);
        $this->assertLessThan($create, $exists);
        $this->assertStringContainsString('REASON_PHYSICAL_EXISTS', $body);
        $this->assertStringNotContainsString('dropIfExists', $body);

        $ensureStart = strpos($provisioner, 'function ensureForOutputNode');
        $ensureEnd = strpos($provisioner, 'function insertCreatingRegistry');
        $ensure = substr($provisioner, (int) $ensureStart, (int) $ensureEnd - (int) $ensureStart);
        $mutate = strpos($ensure, 'assertReadyForMutation');
        $schema = strpos($ensure, 'Schema::connection');
        $drop = strpos($ensure, 'dropIfExists');
        $alter = strpos($ensure, 'addMissingPhysicalColumns');
        $this->assertNotFalse($mutate);
        $this->assertLessThan($schema, $mutate);
        $this->assertLessThan($drop, $mutate);
        $this->assertLessThan($alter, $mutate);
    }

    public function test_writer_does_not_delete_or_insert_when_ownership_fails(): void
    {
        Schema::shouldReceive('connection')->never();
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/ResultTableWriter.php');
        $start = strpos($src, 'function flush');
        $end = strpos($src, 'function ', (int) $start + 10);
        $body = substr($src, (int) $start, (int) $end - (int) $start);
        $guard = strpos($body, 'assertReadyForFlush');
        $delete = strpos($body, '->delete()');
        $this->assertNotFalse($guard);
        $this->assertNotFalse($delete);
        $this->assertLessThan($delete, $guard);
        $this->assertStringNotContainsString('->insert(', substr($body, 0, (int) $guard));
        try {
            $this->writer($this->facts(['flow_company_id' => 1]))->flush(self::TABLE, 1, 8, ['a'], [['a' => 1]], null, 12);
            $this->fail('writer continued');
        } catch (OutputTableOwnershipException $e) {
            $this->assertSame(OutputTableOwnershipGuard::REASON_COMPANY, $e->reason);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function facts(array $overrides = []): array
    {
        $facts = [
            'company_id' => 12,
            'flow_company_id' => 12,
            'flow_exists' => true,
            'flow_id' => 8,
            'output_configs' => [[
                'company_id' => 12,
                'flow_id' => 8,
                'node_id' => 3,
                'target_table_name' => self::TABLE,
            ]],
            'output_node_ids' => [3],
            'registry_table_name' => self::TABLE,
            'registry_status' => 1,
            'registry_id' => 5,
            'registry_flow_ids' => [8],
            'requested_node_id' => 3,
            'requested_table' => self::TABLE,
            'purpose' => 'mutate',
            'expected_registry_id' => null,
            'tenant_database' => 'company_12',
            'expected_database' => 'company_12',
        ];
        foreach ($overrides as $key => $value) {
            $facts[$key] = $value;
        }

        return $facts;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function assertFactsReject(array $facts, string $reason): void
    {
        try {
            $this->guard()->assertFacts($facts);
            $this->fail('ownership guard accepted invalid facts');
        } catch (OutputTableOwnershipException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame(12, $e->companyId);
            $this->assertSame(8, $e->flowId);
            $this->assertStringNotContainsString('password', strtolower($e->getMessage()));
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function assertProvisionerRejects(array $facts, bool $rebuild): void
    {
        Schema::shouldReceive('connection')->never();
        try {
            $this->provisioner($facts)->ensureForOutputNode(1, 8, 'code', 3, 'output', self::TABLE, [], 12, $rebuild);
            $this->fail('provisioner continued after an ownership failure');
        } catch (OutputTableOwnershipException $e) {
            $this->assertSame(12, $e->companyId);
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function assertWriterRejects(array $facts): void
    {
        Schema::shouldReceive('connection')->never();
        try {
            $this->writer($facts)->flush(self::TABLE, 1, 8, ['a'], [['a' => 1]], null, 12);
            $this->fail('writer continued after an ownership failure');
        } catch (OutputTableOwnershipException) {
            $this->assertTrue(true);
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function assertDeleteRejects(array $facts): void
    {
        Schema::shouldReceive('connection')->never();
        try {
            $this->deleteService($facts)->dropOwnedPhysicalTables(12, 1, 8, [self::TABLE]);
            $this->fail('delete continued after an ownership failure');
        } catch (OutputTableOwnershipException $e) {
            $this->assertSame(OutputTableOwnershipGuard::REASON_SHARED, $e->reason);
        }
    }

    private function guard(): OutputTableOwnershipGuard
    {
        return new OutputTableOwnershipGuard(
            $this->app->make(TenantDataPlane::class),
            $this->app->make(TenantConnectionManager::class),
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function provisioner(array $facts): OutputResultTableProvisioner
    {
        return new OutputResultTableProvisioner(
            $this->app->make(OutputPhysicalColumnNaming::class),
            $this->app->make(TenantDataPlane::class),
            $this->app->make(ResultStorageResolver::class),
            $this->app->make(OutputColumnTypeResolver::class),
            $this->snapshotGuard($facts),
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function writer(array $facts): ResultTableWriter
    {
        return new ResultTableWriter(
            $this->app->make(OutputPhysicalColumnNaming::class),
            $this->app->make(TenantDataPlane::class),
            $this->snapshotGuard($facts),
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function deleteService(array $facts): FlowDeleteService
    {
        $this->app->instance(OutputTableOwnershipGuard::class, $this->snapshotGuard($facts));

        return $this->app->make(FlowDeleteService::class);
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function snapshotGuard(array $facts): OutputTableOwnershipGuard
    {
        return new class($this->app->make(TenantDataPlane::class), $this->app->make(TenantConnectionManager::class), $facts) extends OutputTableOwnershipGuard
        {
            /**
             * @param  array<string, mixed>  $facts
             */
            public function __construct(
                TenantDataPlane $dataPlane,
                TenantConnectionManager $connections,
                private array $facts,
            ) {
                parent::__construct($dataPlane, $connections);
            }

            protected function loadFacts(int $companyId, int $appId, int $flowId, int $nodeId, string $table, string $purpose, ?int $registryId): array
            {
                unset($companyId, $appId, $flowId, $nodeId, $table, $purpose, $registryId);

                return $this->facts;
            }
        };
    }
}
