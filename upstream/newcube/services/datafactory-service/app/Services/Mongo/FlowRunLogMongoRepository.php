<?php

namespace App\Services\Mongo;

use Illuminate\Support\Str;

/**
 * Run-log storage backed by MongoDB collection `df_flow_run_logs`.
 *
 * Replaces direct MySQL writes to the df_flow_run_logs table with batch
 * inserts into MongoDB. Read queries (by run_id + log_time) are also served
 * from MongoDB. The TTL index on log_time auto-purges logs after 90 days.
 */
final class FlowRunLogMongoRepository
{
    public function __construct(
        private readonly DataFactoryMongoClient $mongo,
    ) {}

    private const COLLECTION = 'df_flow_run_logs';

    /**
     * @param array<string, mixed> $logEntry Expected keys: run_id, flow_id, app_id, node_id, log_level, log_time, message, detail_json
     */
    public function append(array $logEntry): void
    {
        $doc = [
            'run_id' => (int) ($logEntry['run_id'] ?? 0),
            'flow_id' => (int) ($logEntry['flow_id'] ?? 0),
            'app_id' => (int) ($logEntry['app_id'] ?? 0),
            'node_id' => isset($logEntry['node_id']) ? (int) $logEntry['node_id'] : null,
            'log_level' => Str::limit((string) ($logEntry['log_level'] ?? 'INFO'), 16, ''),
            'log_time' => $this->toMongoDate($logEntry['log_time'] ?? null),
            'message' => Str::limit((string) ($logEntry['message'] ?? ''), 1000, ''),
            'detail' => $logEntry['detail_json'] ?? $logEntry['detail'] ?? null,
        ];

        $this->mongo->insertOne(self::COLLECTION, $doc);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    public function appendBatch(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $docs = [];
        foreach ($entries as $entry) {
            $docs[] = [
                'run_id' => (int) ($entry['run_id'] ?? 0),
                'flow_id' => (int) ($entry['flow_id'] ?? 0),
                'app_id' => (int) ($entry['app_id'] ?? 0),
                'node_id' => isset($entry['node_id']) ? (int) $entry['node_id'] : null,
                'log_level' => Str::limit((string) ($entry['log_level'] ?? 'INFO'), 16, ''),
                'log_time' => $this->toMongoDate($entry['log_time'] ?? null),
                'message' => Str::limit((string) ($entry['message'] ?? ''), 1000, ''),
                'detail' => $entry['detail_json'] ?? $entry['detail'] ?? null,
            ];
        }

        $this->mongo->insertMany(self::COLLECTION, $docs);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByRunId(int $runId, int $limit = 500): array
    {
        $docs = $this->mongo->find(self::COLLECTION, ['run_id' => $runId], [
            'sort' => ['log_time' => 1],
            'limit' => $limit,
        ]);

        return array_map(function (array $doc): array {
            return [
                'log_level' => (string) ($doc['log_level'] ?? ''),
                'log_time' => $this->fromMongoDate($doc['log_time'] ?? null),
                'message' => (string) ($doc['message'] ?? ''),
                'detail_json' => $doc['detail'] ?? null,
            ];
        }, $docs);
    }

    public function deleteByFlowId(int $flowId): int
    {
        return $this->mongo->deleteMany(self::COLLECTION, ['flow_id' => $flowId]);
    }

    public function deleteByRunId(int $runId): int
    {
        return $this->mongo->deleteMany(self::COLLECTION, ['run_id' => $runId]);
    }

    private function toMongoDate(mixed $value): \MongoDB\BSON\UTCDateTime
    {
        if ($value instanceof \DateTimeInterface) {
            return new \MongoDB\BSON\UTCDateTime((int) ($value->getTimestamp() * 1000));
        }
        if (is_string($value) && $value !== '') {
            try {
                $dt = new \DateTimeImmutable($value);

                return new \MongoDB\BSON\UTCDateTime((int) ($dt->getTimestamp() * 1000));
            } catch (\Throwable) {
                // fall through
            }
        }

        return new \MongoDB\BSON\UTCDateTime((int) (microtime(true) * 1000));
    }

    private function fromMongoDate(mixed $value): ?string
    {
        if ($value instanceof \MongoDB\BSON\UTCDateTime) {
            return $value->toDateTime()->format('c');
        }
        if (is_string($value)) {
            return $value;
        }

        return null;
    }
}
