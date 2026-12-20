<?php

namespace App\Services\Mongo;

/**
 * Stores large text fields from df_flow_runs in MongoDB collection `df_flow_run_details`.
 *
 * Fields stored: sql_snapshot, error_message, error_stack, input_summary_json, output_summary_json.
 * MySQL df_flow_runs retains compact status/timing fields for list queries.
 */
final class FlowRunDetailMongoRepository
{
    public function __construct(
        private readonly DataFactoryMongoClient $mongo,
    ) {}

    private const COLLECTION = 'df_flow_run_details';

    /**
     * @param array<string, mixed> $detail  Keys: run_id, sql_snapshot, error_message, error_stack, input_summary, output_summary
     */
    public function upsert(int $runId, array $detail): void
    {
        $this->mongo->deleteMany(self::COLLECTION, ['run_id' => $runId]);
        $this->mongo->insertOne(self::COLLECTION, array_merge($detail, ['run_id' => $runId]));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByRunId(int $runId): ?array
    {
        $docs = $this->mongo->find(self::COLLECTION, ['run_id' => $runId], ['limit' => 1]);
        if ($docs === []) {
            return null;
        }

        $doc = $docs[0];
        unset($doc['_id']);

        return $doc;
    }

    public function deleteByRunId(int $runId): void
    {
        $this->mongo->deleteMany(self::COLLECTION, ['run_id' => $runId]);
    }
}
