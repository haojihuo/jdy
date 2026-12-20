<?php

namespace App\Services\Mongo;

/**
 * Low-level MongoDB client for the Data Factory control-plane database.
 *
 * Uses the ext-mongodb driver directly (same pattern as TenantSelfCrudProbeService).
 * All collections live in a single shared database (configurable via MONGODB_DF_DATABASE).
 */
final class DataFactoryMongoClient
{
    private ?\MongoDB\Driver\Manager $manager = null;

    private function manager(): \MongoDB\Driver\Manager
    {
        if ($this->manager === null) {
            $cfg = (array) config('tenant.mongodb', []);
            $host = (string) ($cfg['host'] ?? '127.0.0.1');
            $port = (int) ($cfg['port'] ?? 27017);
            $username = (string) ($cfg['username'] ?? '');
            $password = (string) ($cfg['password'] ?? '');
            $authDb = (string) ($cfg['auth_db'] ?? 'admin');

            if ($username !== '' && $password !== '') {
                $dsn = sprintf(
                    'mongodb://%s:%s@%s:%d/?authSource=%s',
                    rawurlencode($username),
                    rawurlencode($password),
                    $host,
                    $port,
                    rawurlencode($authDb)
                );
            } else {
                $dsn = sprintf('mongodb://%s:%d/', $host, $port);
            }

            $this->manager = new \MongoDB\Driver\Manager($dsn);
        }

        return $this->manager;
    }

    private function database(): string
    {
        return (string) (env('MONGODB_DF_DATABASE', 'newcube_datafactory'));
    }

    private function ns(string $collection): string
    {
        return $this->database().'.'.$collection;
    }

    /**
     * @param array<string, mixed> $document
     */
    public function insertOne(string $collection, array $document): void
    {
        $bulk = new \MongoDB\Driver\BulkWrite();
        $bulk->insert($document);
        $this->manager()->executeBulkWrite($this->ns($collection), $bulk);
    }

    /**
     * @param list<array<string, mixed>> $documents
     */
    public function insertMany(string $collection, array $documents): void
    {
        if ($documents === []) {
            return;
        }
        $bulk = new \MongoDB\Driver\BulkWrite();
        foreach ($documents as $doc) {
            $bulk->insert($doc);
        }
        $this->manager()->executeBulkWrite($this->ns($collection), $bulk);
    }

    /**
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    public function find(string $collection, array $filter = [], array $options = []): array
    {
        $query = new \MongoDB\Driver\Query($filter, $options);
        $cursor = $this->manager()->executeQuery($this->ns($collection), $query);
        $results = [];
        foreach ($cursor as $doc) {
            $results[] = (array) $doc;
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function deleteMany(string $collection, array $filter): int
    {
        $bulk = new \MongoDB\Driver\BulkWrite();
        $bulk->delete($filter, ['limit' => 0]);
        $result = $this->manager()->executeBulkWrite($this->ns($collection), $bulk);

        return $result->getDeletedCount();
    }

    /**
     * Execute a MongoDB command (e.g. for creating indexes).
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public function command(array $command): array
    {
        $cmd = new \MongoDB\Driver\Command($command);
        $cursor = $this->manager()->executeCommand($this->database(), $cmd);
        $arr = $cursor->toArray();

        return count($arr) > 0 ? (array) $arr[0] : [];
    }

    /**
     * Ensure required indexes exist for Data Factory collections.
     */
    public function ensureIndexes(): void
    {
        $this->command([
            'createIndexes' => 'df_flow_run_logs',
            'indexes' => [
                [
                    'key' => ['run_id' => 1, 'log_time' => 1],
                    'name' => 'run_id_log_time',
                ],
                [
                    'key' => ['flow_id' => 1],
                    'name' => 'flow_id',
                ],
                [
                    'key' => ['log_time' => 1],
                    'name' => 'log_time_ttl',
                    'expireAfterSeconds' => 90 * 86400,
                ],
            ],
        ]);

        $this->command([
            'createIndexes' => 'df_flow_run_details',
            'indexes' => [
                [
                    'key' => ['run_id' => 1],
                    'name' => 'run_id_unique',
                    'unique' => true,
                ],
            ],
        ]);

        $this->command([
            'createIndexes' => 'df_audit_logs',
            'indexes' => [
                [
                    'key' => ['app_id' => 1, 'created_at' => -1],
                    'name' => 'app_id_created_at',
                ],
                [
                    'key' => ['entity_type' => 1, 'entity_id' => 1],
                    'name' => 'entity_type_id',
                ],
                [
                    'key' => ['created_at' => 1],
                    'name' => 'created_at_ttl',
                    'expireAfterSeconds' => 365 * 86400,
                ],
            ],
        ]);

        $this->command([
            'createIndexes' => 'df_source_previews',
            'indexes' => [
                [
                    'key' => ['app_id' => 1, 'source_code' => 1, 'company_id' => 1],
                    'name' => 'source_lookup',
                    'unique' => true,
                ],
            ],
        ]);
    }
}
