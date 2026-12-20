<?php

namespace App\Services\Flow;

use App\Models\DfFlow;
use App\Models\DfFlowNode;
use App\Models\DfNodeOutputConfig;
use App\Models\DfResultTable;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantDataPlane;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Proves that a data-factory output table belongs to the current company,
 * the current flow, and the current output node before any physical DDL/DML.
 *
 * node_id is read from the current graph only. It is not stored on df_result_tables.
 */
class OutputTableOwnershipGuard
{
    public const REASON_COMPANY = 'company mismatch';

    public const REASON_FLOW = 'flow mismatch';

    public const REASON_NODE = 'node mismatch';

    public const REASON_TABLE = 'table mismatch';

    public const REASON_SHARED = 'shared table';

    public const REASON_UNREGISTERED = 'unregistered table';

    public const REASON_OUTPUT_COUNT = 'output config count';

    public const REASON_TENANT_DATABASE = 'tenant database mismatch';

    public const REASON_CREATING = 'creating registry missing';

    public const REASON_UNSAFE_NAME = 'unsafe table name';

    public const REASON_PHYSICAL_EXISTS = 'physical table already exists';

    public const REASON_PHYSICAL_MISSING = 'physical table missing';

    private const NAME_ATTEMPTS = 5;

    public function __construct(
        private readonly TenantDataPlane $dataPlane,
        private readonly TenantConnectionManager $connections,
    ) {}

    /**
     * @param  array<string, mixed>  $facts
     */
    public function assertFacts(array $facts): void
    {
        $companyId = (int) ($facts['company_id'] ?? 0);
        $flowId = (int) ($facts['flow_id'] ?? 0);
        $table = (string) ($facts['requested_table'] ?? '');
        $fail = function (string $reason) use ($companyId, $flowId, $table): void {
            throw new OutputTableOwnershipException($reason, $companyId, $flowId, $table);
        };

        if ($companyId < 1) {
            $fail(self::REASON_COMPANY);
        }
        if (empty($facts['flow_exists'])) {
            $fail(self::REASON_FLOW);
        }
        if ((int) ($facts['flow_company_id'] ?? 0) !== $companyId) {
            $fail(self::REASON_COMPANY);
        }

        $configs = $facts['output_configs'] ?? [];
        if (! is_array($configs) || count($configs) !== 1) {
            $fail(self::REASON_OUTPUT_COUNT);
        }
        $config = $configs[0];
        if (! is_array($config)) {
            $fail(self::REASON_OUTPUT_COUNT);
        }
        if ((int) ($config['company_id'] ?? 0) !== $companyId) {
            $fail(self::REASON_COMPANY);
        }
        if ((int) ($config['flow_id'] ?? 0) !== $flowId) {
            $fail(self::REASON_FLOW);
        }

        $nodeId = (int) ($facts['requested_node_id'] ?? 0);
        if ((int) ($config['node_id'] ?? 0) !== $nodeId) {
            $fail(self::REASON_NODE);
        }
        $outputNodeIds = array_map('intval', is_array($facts['output_node_ids'] ?? null) ? $facts['output_node_ids'] : []);
        if (! in_array($nodeId, $outputNodeIds, true)) {
            $fail(self::REASON_NODE);
        }
        if ((string) ($config['target_table_name'] ?? '') !== $table || $table === '') {
            $fail(self::REASON_TABLE);
        }

        $registered = $facts['registry_table_name'] ?? null;
        if (is_string($registered) && $registered !== '' && $registered !== (string) ($config['target_table_name'] ?? '')) {
            $fail(self::REASON_TABLE);
        }
        if (! is_string($registered) || $registered !== $table) {
            $fail(self::REASON_UNREGISTERED);
        }

        $purpose = (string) ($facts['purpose'] ?? 'mutate');
        $status = $facts['registry_status'] ?? null;
        if ($purpose === 'create') {
            if ((int) $status !== 0 || (int) ($facts['registry_id'] ?? 0) !== (int) ($facts['expected_registry_id'] ?? 0)) {
                $fail(self::REASON_CREATING);
            }
        } elseif ((int) $status !== 1) {
            $fail(self::REASON_UNREGISTERED);
        }

        $owners = array_values(array_unique(array_map('intval', is_array($facts['registry_flow_ids'] ?? null) ? $facts['registry_flow_ids'] : [])));
        sort($owners);
        $expectedOwners = [$flowId];
        if ($owners !== $expectedOwners) {
            $fail(self::REASON_SHARED);
        }

        $expectedDb = (string) ($facts['expected_database'] ?? '');
        $actualDb = (string) ($facts['tenant_database'] ?? '');
        if ($expectedDb === '' || $actualDb !== $expectedDb || ! str_ends_with($expectedDb, '_'.$companyId)) {
            $fail(self::REASON_TENANT_DATABASE);
        }
    }

    public function assertReadyForMutation(int $companyId, int $appId, int $flowId, int $nodeId, string $table): void
    {
        if ($companyId < 1) {
            throw new OutputTableOwnershipException(self::REASON_COMPANY, $companyId, $flowId, $table);
        }
        $this->dataPlane->configureForCompany($companyId);
        $facts = $this->loadFacts($companyId, $appId, $flowId, $nodeId, $table, 'mutate', null);
        $facts['purpose'] = 'mutate';
        $facts['requested_node_id'] = $nodeId;
        $facts['requested_table'] = $table;
        $this->assertFacts($this->applyTenant($facts, $companyId));
    }

    public function assertReadyForFlush(int $companyId, int $appId, int $flowId, string $table): void
    {
        if ($companyId < 1) {
            throw new OutputTableOwnershipException(self::REASON_COMPANY, $companyId, $flowId, $table);
        }
        $this->dataPlane->configureForCompany($companyId);
        $facts = $this->loadFacts($companyId, $appId, $flowId, 0, $table, 'mutate', null);
        $configs = is_array($facts['output_configs'] ?? null) ? $facts['output_configs'] : [];
        if (count($configs) === 1 && is_array($configs[0])) {
            $facts['requested_node_id'] = (int) ($configs[0]['node_id'] ?? 0);
        }
        $facts['purpose'] = 'mutate';
        $facts['requested_table'] = $table;
        $this->assertFacts($this->applyTenant($facts, $companyId));
    }

    public function assertReadyForCreate(int $companyId, int $appId, int $flowId, int $nodeId, string $table, int $registryId): void
    {
        if ($companyId < 1 || $registryId < 1) {
            throw new OutputTableOwnershipException(self::REASON_CREATING, $companyId, $flowId, $table);
        }
        $this->dataPlane->configureForCompany($companyId);
        $facts = $this->loadFacts($companyId, $appId, $flowId, $nodeId, $table, 'create', $registryId);
        $facts['purpose'] = 'create';
        $facts['expected_registry_id'] = $registryId;
        $facts['requested_node_id'] = $nodeId;
        $facts['requested_table'] = $table;
        $this->assertFacts($this->applyTenant($facts, $companyId));
    }

    /**
     * @param  list<string>  $tables
     */
    public function assertPhysicalDeleteAllowed(int $companyId, int $appId, int $flowId, array $tables): void
    {
        if ($companyId < 1) {
            throw new OutputTableOwnershipException(self::REASON_COMPANY, $companyId, $flowId, '');
        }
        $this->dataPlane->configureForCompany($companyId);
        foreach ($tables as $table) {
            $table = trim((string) $table);
            $facts = $this->loadFacts($companyId, $appId, $flowId, 0, $table, 'mutate', null);
            $configs = is_array($facts['output_configs'] ?? null) ? $facts['output_configs'] : [];
            if (count($configs) === 1 && is_array($configs[0])) {
                $facts['requested_node_id'] = (int) ($configs[0]['node_id'] ?? 0);
            }
            $facts['purpose'] = 'mutate';
            $facts['requested_table'] = $table;
            $this->assertFacts($this->applyTenant($facts, $companyId));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    public static function assertSingleOutputPayload(array $nodes): void
    {
        if (self::outputNodeCount($nodes) !== 1) {
            throw ValidationException::withMessages([
                'nodes' => "\u{8f93}\u{51fa}\u{8282}\u{70b9}\u{6570}\u{91cf}\u{5fc5}\u{987b}\u{6070}\u{597d}\u{4e3a} 1",
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    public static function outputNodeCount(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $type = (string) ($node['type'] ?? $node['node_type'] ?? '');
            if ($type === 'output') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Client-supplied physical names are ignored. A registered flow keeps its registry name.
     */
    public static function tableNameForSave(string $clientName, ?string $registeredName, int $companyId, int $appId, int $flowId): string
    {
        unset($clientName);
        if (is_string($registeredName) && $registeredName !== '') {
            return $registeredName;
        }

        return self::serverTableName($companyId, $appId, $flowId);
    }

    public static function serverTableName(int $companyId, int $appId, int $flowId): string
    {
        $rand = bin2hex(random_bytes(4));
        $name = 'df_rt_'.$companyId.'_'.$appId.'_'.$flowId.'_'.$rand;
        if ($companyId < 1 || $appId < 1 || $flowId < 1 || strlen($name) > 64 || ! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new OutputTableOwnershipException(self::REASON_UNSAFE_NAME, $companyId, $flowId, $name);
        }

        return $name;
    }

    /**
     * @param  callable(string): int  $insert
     * @return array{id: int, table: string}
     */
    public static function reserveUniqueName(int $companyId, int $appId, int $flowId, callable $insert): array
    {
        $lastConflict = null;
        for ($attempt = 0; $attempt < self::NAME_ATTEMPTS; $attempt++) {
            $name = self::serverTableName($companyId, $appId, $flowId);
            try {
                $id = (int) $insert($name);

                return ['id' => $id, 'table' => $name];
            } catch (Throwable $e) {
                if (! self::isUniqueConflict($e)) {
                    throw $e;
                }
                $lastConflict = $e;
            }
        }

        throw new OutputTableOwnershipException(
            'unique table name retries exhausted',
            $companyId,
            $flowId,
            $lastConflict instanceof OutputTableNameConflict ? $lastConflict->tableName : '',
        );
    }

    public static function isUniqueConflict(Throwable $e): bool
    {
        return $e instanceof UniqueConstraintViolationException || $e instanceof OutputTableNameConflict;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function rowsAfterCompensation(array $rows, int $id, int $companyId, int $flowId, string $table): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if (self::creatingRowIsThisRequest($row, $id, $companyId, $flowId, $table)) {
                continue;
            }
            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function creatingRowIsThisRequest(array $row, int $id, int $companyId, int $flowId, string $table): bool
    {
        return (int) ($row['id'] ?? 0) === $id
            && (int) ($row['company_id'] ?? 0) === $companyId
            && (int) ($row['flow_id'] ?? 0) === $flowId
            && (string) ($row['table_name'] ?? '') === $table
            && (int) ($row['status'] ?? -1) === 0;
    }

    public static function deleteCreatingRegistry(int $id, int $companyId, int $flowId, string $table): int
    {
        if ($id < 1 || $companyId < 1 || $flowId < 1 || $table === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return 0;
        }

        return DfResultTable::query()
            ->where('id', $id)
            ->where('company_id', $companyId)
            ->where('flow_id', $flowId)
            ->where('table_name', $table)
            ->where('status', 0)
            ->delete();
    }

    /**
     * @return array<string, mixed>
     */
    protected function loadFacts(int $companyId, int $appId, int $flowId, int $nodeId, string $table, string $purpose, ?int $registryId): array
    {
        unset($nodeId);
        $flow = DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->first();
        $configs = DfNodeOutputConfig::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->get(['company_id', 'flow_id', 'node_id', 'target_table_name']);
        $outputNodeIds = DfFlowNode::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->where('node_type', 'output')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $registryQuery = DfResultTable::query()
            ->where('company_id', $companyId)
            ->where('app_id', $appId)
            ->where('flow_id', $flowId);
        if ($purpose === 'create') {
            $registryQuery->where('id', (int) $registryId)->where('table_name', $table)->where('status', 0);
        } else {
            $registryQuery->where('status', 1);
        }
        $registry = $registryQuery->first();
        $owners = DfResultTable::query()
            ->where('company_id', $companyId)
            ->where('table_name', $table)
            ->pluck('flow_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return [
            'company_id' => $companyId,
            'flow_company_id' => $flow !== null && is_numeric($flow->company_id) ? (int) $flow->company_id : 0,
            'flow_exists' => $flow !== null,
            'flow_id' => $flowId,
            'output_configs' => $configs->map(static function ($row): array {
                return [
                    'company_id' => is_numeric($row->company_id) ? (int) $row->company_id : 0,
                    'flow_id' => (int) $row->flow_id,
                    'node_id' => (int) $row->node_id,
                    'target_table_name' => (string) $row->target_table_name,
                ];
            })->all(),
            'output_node_ids' => $outputNodeIds,
            'registry_table_name' => $registry !== null ? (string) $registry->table_name : null,
            'registry_status' => $registry !== null ? (int) $registry->status : null,
            'registry_id' => $registry !== null ? (int) $registry->id : null,
            'registry_flow_ids' => $owners,
            'requested_node_id' => 0,
            'requested_table' => $table,
            'purpose' => $purpose,
            'expected_registry_id' => $registryId,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function applyTenant(array $facts, int $companyId): array
    {
        $expected = $this->connections->tenantMysqlDatabaseName($companyId);
        $live = config('database.connections.tenant_mysql.database');
        $live = is_string($live) ? $live : '';
        $readerDb = isset($facts['tenant_database']) ? (string) $facts['tenant_database'] : '';
        if ($live !== $expected) {
            $facts['tenant_database'] = $live;
        } elseif ($readerDb !== '' && $readerDb !== $expected) {
            $facts['tenant_database'] = $readerDb;
        } else {
            $facts['tenant_database'] = $live;
        }
        $facts['expected_database'] = $expected;

        return $facts;
    }
}

final class OutputTableOwnershipException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $companyId,
        public readonly int $flowId,
        public readonly string $tableName,
    ) {
        parent::__construct(
            'output table ownership denied: '.$reason
            .' company_id='.$companyId
            .' flow_id='.$flowId
            .' table='.$tableName
        );
    }
}

final class OutputTableNameConflict extends RuntimeException
{
    public function __construct(public readonly string $tableName)
    {
        parent::__construct('output table name conflict: '.$tableName);
    }
}
