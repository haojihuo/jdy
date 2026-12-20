<?php

namespace App\Services\Mongo;

/**
 * Stores large source preview / sample data in MongoDB collection `df_source_previews`.
 *
 * Separates bulky sample_rows_json, preview_layout_json, and column stats
 * from MySQL to reduce IO on the core df_data_sources and df_file_import_jobs tables.
 */
final class SourcePreviewMongoRepository
{
    public function __construct(
        private readonly DataFactoryMongoClient $mongo,
    ) {}

    private const COLLECTION = 'df_source_previews';

    /**
     * Store or replace preview data for a data source.
     *
     * @param array<string, mixed> $previewData  Expected keys: sample_rows, preview_layout, column_stats
     */
    public function upsert(int $appId, string $sourceCode, ?int $companyId, array $previewData): void
    {
        $filter = [
            'app_id' => $appId,
            'source_code' => $sourceCode,
            'company_id' => $companyId,
        ];
        $this->mongo->deleteMany(self::COLLECTION, $filter);
        $this->mongo->insertOne(self::COLLECTION, array_merge($filter, $previewData, [
            'updated_at' => new \MongoDB\BSON\UTCDateTime((int) (time() * 1000)),
        ]));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $appId, string $sourceCode, ?int $companyId): ?array
    {
        $docs = $this->mongo->find(self::COLLECTION, [
            'app_id' => $appId,
            'source_code' => $sourceCode,
            'company_id' => $companyId,
        ], ['limit' => 1]);

        if ($docs === []) {
            return null;
        }

        $doc = $docs[0];
        unset($doc['_id']);

        return $doc;
    }

    public function delete(int $appId, string $sourceCode, ?int $companyId): void
    {
        $this->mongo->deleteMany(self::COLLECTION, [
            'app_id' => $appId,
            'source_code' => $sourceCode,
            'company_id' => $companyId,
        ]);
    }
}
